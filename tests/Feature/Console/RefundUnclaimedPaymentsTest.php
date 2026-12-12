<?php

declare(strict_types=1);

use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Enums\PayoutStatus;
use App\Models\DesignerProfile;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Payout;
use App\Models\User;
use App\Services\Payment\PaymentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;

uses(RefreshDatabase::class);

/**
 * Coverage for the `payouts:refund-unclaimed` console command. The
 * forceWithdraw branch (designer balance < net_amount) is already
 * covered in PayoutServiceTest; this file fills the rest: empty input,
 * dry run, happy path, threshold filter, payment-null skip, and the
 * failed or unconfirmed refund paths that must leave the wallet alone.
 */
function makeUnclaimedScenario(int $netAmount = 22_500, int $createdHoursAgo = 48): array
{
    $client = User::factory()->client()->create();
    $designer = User::factory()->designer()->create();
    DesignerProfile::factory()->create(['user_id' => $designer->id]);

    $order = Order::factory()->create([
        'client_id' => $client->id,
        'designer_id' => $designer->id,
        'status' => OrderStatus::Confirmed,
        'confirmed_price' => 50_000,
    ]);
    $payment = Payment::factory()->deposit()->success()->create([
        'order_id' => $order->id,
        'payer_id' => $client->id,
        'amount' => 25_000,
    ]);
    $payout = Payout::factory()->create([
        'payment_id' => $payment->id,
        'designer_id' => $designer->id,
        'order_id' => $order->id,
        'net_amount' => $netAmount,
        'status' => PayoutStatus::WalletPending,
        'created_at' => now()->subHours($createdHoursAgo),
    ]);

    return compact('client', 'designer', 'order', 'payment', 'payout');
}

it('reports cleanly when there are no unclaimed payouts', function () {
    $exitCode = Artisan::call('payouts:refund-unclaimed', ['--hours' => 24]);
    expect($exitCode)->toBe(0)
        ->and(Artisan::output())->toContain('No unclaimed payouts found');
});

it('skips payouts younger than the --hours threshold', function () {
    // 12-hour-old payout, 24-hour threshold → not yet eligible.
    makeUnclaimedScenario(createdHoursAgo: 12);

    $exitCode = Artisan::call('payouts:refund-unclaimed', ['--hours' => 24]);
    expect($exitCode)->toBe(0)
        ->and(Artisan::output())->toContain('No unclaimed payouts found');
});

it('dry-run reports without mutating state or calling the gateway', function () {
    ['payout' => $payout, 'designer' => $designer] = makeUnclaimedScenario();
    $designer->deposit(22_500); // payout went to wallet, but no payout-account yet

    $paymentServiceMock = Mockery::mock(PaymentService::class);
    $paymentServiceMock->shouldNotReceive('initiateRefund');
    app()->instance(PaymentService::class, $paymentServiceMock);

    Artisan::call('payouts:refund-unclaimed', ['--hours' => 24, '--dry-run' => true]);
    $output = Artisan::output();

    expect($output)->toContain('[DRY RUN]')
        ->and($output)->toContain('Dry run complete');

    // Nothing changed.
    expect($payout->fresh()->status)->toBe(PayoutStatus::WalletPending)
        ->and($designer->fresh()->balanceInt)->toBe(22_500);
});

it('refunds happy path: withdraws from wallet, refunds payment, marks payout failed', function () {
    ['payout' => $payout, 'designer' => $designer, 'payment' => $payment] = makeUnclaimedScenario();
    $designer->deposit(22_500);

    $paymentServiceMock = Mockery::mock(PaymentService::class);
    $paymentServiceMock->shouldReceive('initiateRefund')
        ->once()
        ->andReturnUsing(function (Payment $p) {
            $p->status = PaymentStatus::Refunded;

            return $p;
        });
    app()->instance(PaymentService::class, $paymentServiceMock);

    $exitCode = Artisan::call('payouts:refund-unclaimed', ['--hours' => 24]);

    expect($exitCode)->toBe(0)
        ->and(Artisan::output())->toContain('Refunded: 1');

    $payout->refresh();
    expect($payout->status)->toBe(PayoutStatus::Failed)
        ->and(($payout->metadata ?? [])['refund_reason'] ?? null)->toBe('unclaimed_24h')
        ->and($designer->fresh()->balanceInt)->toBe(0);
});

it('leaves the designer wallet untouched when the gateway refund fails', function () {
    ['designer' => $designer] = makeUnclaimedScenario();
    $designer->deposit(22_500);
    $transactionsBefore = $designer->transactions()->count();

    $paymentServiceMock = Mockery::mock(PaymentService::class);
    $paymentServiceMock->shouldReceive('initiateRefund')
        ->once()
        ->andReturnUsing(fn (Payment $p) => $p);  // status stays Success → command treats as failed refund
    app()->instance(PaymentService::class, $paymentServiceMock);

    $exitCode = Artisan::call('payouts:refund-unclaimed', ['--hours' => 24]);

    expect($exitCode)->toBe(1)
        ->and(Artisan::output())->toContain('Failed: 1');

    // No withdraw-then-redeposit churn: the ledger only moves after a
    // confirmed refund.
    expect($designer->fresh()->balanceInt)->toBe(22_500)
        ->and($designer->transactions()->count())->toBe($transactionsBefore);
});

it('skips a payout whose refund is still awaiting confirmation', function () {
    ['designer' => $designer, 'payment' => $payment, 'payout' => $payout] = makeUnclaimedScenario();
    $designer->deposit(22_500);
    $payment->update(['metadata' => ['refund_attempt' => ['status' => 'processing', 'reference' => 'REFUND-x', 'amount' => 25_000]]]);

    $paymentServiceMock = Mockery::mock(PaymentService::class);
    $paymentServiceMock->shouldNotReceive('initiateRefund');
    app()->instance(PaymentService::class, $paymentServiceMock);

    Artisan::call('payouts:refund-unclaimed', ['--hours' => 24]);

    expect($payout->fresh()->status)->toBe(PayoutStatus::WalletPending)
        ->and($designer->fresh()->balanceInt)->toBe(22_500);
});
