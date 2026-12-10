<?php

declare(strict_types=1);

use App\Enums\PaymentProvider;
use App\Enums\PaymentStatus;
use App\Enums\PayoutStatus;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Payout;
use App\Models\User;
use App\Models\WalletAccount;
use App\Services\Payment\FeeService;
use App\Services\Payment\GatewayResponse;
use App\Services\Payment\MoolreService;
use App\Services\Payment\PaymentGatewayManager;
use App\Services\Payment\PayoutService;
use App\Services\Payment\PaystackService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

/**
 * A designer is paid exactly once per payment, and the wallet ledger never
 * creates money: whatever the gateway says, in whatever order.
 */
beforeEach(function () {
    config(['fees.auto_payout' => true]);

    $this->moolre = Mockery::mock(MoolreService::class);
    $this->moolre->shouldReceive('provider')->andReturn(PaymentProvider::Moolre);
    $this->moolre->shouldReceive('supportsMethod')->andReturn(true);
    $this->moolre->shouldReceive('checkAccountBalance')->andReturn(null);
    $this->paystack = Mockery::mock(PaystackService::class);
    $this->paystack->shouldReceive('provider')->andReturn(PaymentProvider::Paystack);

    $manager = new PaymentGatewayManager(moolre: $this->moolre, paystack: $this->paystack);
    $this->app->instance(PaymentGatewayManager::class, $manager);
    $this->payouts = new PayoutService($manager, new FeeService);
    $this->app->instance(PayoutService::class, $this->payouts);

    $this->designer = User::factory()->create(['phone' => '+233241234567']);
    WalletAccount::factory()->primary()->mtn()->create(['user_id' => $this->designer->id]);
    $client = User::factory()->create();
    $order = Order::factory()->create([
        'designer_id' => $this->designer->id,
        'client_id' => $client->id,
        'confirmed_price' => 50000,
    ]);
    $this->payment = Payment::factory()->create([
        'order_id' => $order->id,
        'payer_id' => $client->id,
        'amount' => 25000,
        'status' => PaymentStatus::Success,
        'provider' => PaymentProvider::Moolre,
    ]);
});

function designerBalance(User $designer): int
{
    return (int) $designer->fresh()->balanceInt;
}

it('holds a payout whose transfer outcome is unknown instead of retrying it', function () {
    $this->moolre->shouldReceive('initiateTransfer')
        ->once()
        ->andReturn(GatewayResponse::unknown(PaymentProvider::Moolre, 'Transfer status unknown.'));

    $payout = $this->payouts->processInstantPayout($this->payment);

    expect($payout->status)->toBe(PayoutStatus::Processing)
        ->and($payout->metadata['needs_reconciliation'])->toBeTrue()
        // The amount stays withdrawn: the money may already have left.
        ->and(designerBalance($this->designer))->toBe(0);

    // A second trigger (webhook + poll) finds the held payout and sends nothing.
    $again = $this->payouts->processInstantPayout($this->payment);
    expect($again->id)->toBe($payout->id)
        ->and(Payout::query()->where('payment_id', $this->payment->id)->count())->toBe(1);
});

it('treats a gateway timeout from Moolre as an unknown outcome', function () {
    Http::fake(['*' => fn () => throw new ConnectionException('timed out')]);
    $moolre = app(MoolreService::class);

    $response = $moolre->initiateTransfer('PAYOUT-x', 1000, '+233241234567', 'mtn', 'Ama', 'test');

    expect($response->success)->toBeFalse()
        ->and($response->outcomeUnknown)->toBeTrue();
});

it('takes the reversal back when a failed payout later turns out to be paid', function () {
    $this->moolre->shouldReceive('initiateTransfer')
        ->once()
        ->andReturn(GatewayResponse::failed(PaymentProvider::Moolre, 'Recipient rejected.'));

    try {
        $this->payouts->processInstantPayout($this->payment);
    } catch (RuntimeException) {
        // A definite failure throws so the job retries.
    }
    $payout = Payout::query()->where('payment_id', $this->payment->id)->firstOrFail();
    $creditedBack = designerBalance($this->designer);
    expect($payout->status)->toBe(PayoutStatus::Failed)
        ->and($creditedBack)->toBe($payout->net_amount);

    $this->payouts->markPayoutSuccess($payout->reference, ['source' => 'late webhook']);

    expect($payout->fresh()->status)->toBe(PayoutStatus::Success)
        ->and(designerBalance($this->designer))->toBe(0);
});

it('never turns a paid payout back into a failure', function () {
    $this->moolre->shouldReceive('initiateTransfer')
        ->once()
        ->andReturn(new GatewayResponse(
            success: true,
            message: 'ok',
            provider: PaymentProvider::Moolre,
            providerReference: 'TX1',
            providerStatus: 'success',
        ));
    $payout = $this->payouts->processInstantPayout($this->payment);
    expect($payout->status)->toBe(PayoutStatus::Success);

    $this->payouts->markPayoutFailed($payout->reference, ['source' => 'stray webhook']);

    expect($payout->fresh()->status)->toBe(PayoutStatus::Success)
        ->and($payout->fresh()->metadata['needs_reconciliation'])->toBeTrue()
        ->and(designerBalance($this->designer))->toBe(0);
});

it('takes the reversal back when an admin marks a failed payout as paid', function () {
    $this->moolre->shouldReceive('initiateTransfer')
        ->once()
        ->andReturn(GatewayResponse::failed(PaymentProvider::Moolre, 'Recipient rejected.'));
    try {
        $this->payouts->processInstantPayout($this->payment);
    } catch (RuntimeException) {
    }
    $payout = Payout::query()->where('payment_id', $this->payment->id)->firstOrFail();

    $this->payouts->markManuallyPaid($payout, 'BANK-123', 'Paid by bank transfer', null);

    expect($payout->fresh()->status)->toBe(PayoutStatus::Success)
        ->and($payout->fresh()->provider_reference)->toBe('BANK-123')
        ->and(designerBalance($this->designer))->toBe(0);
});

it('rejects a second payout for the same payment at the database', function () {
    Payout::factory()->create(['payment_id' => $this->payment->id]);

    expect(fn () => Payout::factory()->create(['payment_id' => $this->payment->id]))
        ->toThrow(UniqueConstraintViolationException::class);
});

it('gives each payout reference a unique suffix', function () {
    $method = new ReflectionMethod(PayoutService::class, 'generatePayoutReference');
    $refs = collect(range(1, 50))->map(fn () => $method->invoke($this->payouts, $this->payment->order_id));

    expect($refs->unique())->toHaveCount(50);
});
