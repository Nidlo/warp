<?php

declare(strict_types=1);

use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentProvider;
use App\Enums\PaymentStatus;
use App\Enums\PaymentType;
use App\Enums\PayoutStatus;
use App\Jobs\ProcessPayoutJob;
use App\Models\DesignerProfile;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Payout;
use App\Models\User;
use App\Models\WalletAccount;
use App\Services\Payment\GatewayResponse;
use App\Services\Payment\MoolreService;
use App\Services\Payment\PaymentGatewayManager;
use App\Services\Payment\PaystackService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;

uses(RefreshDatabase::class);

function ppjMakePayment(): Payment
{
    $designer = User::factory()->designer()->create();
    DesignerProfile::factory()->create(['user_id' => $designer->id]);
    WalletAccount::factory()->primary()->create([
        'user_id' => $designer->id,
        'account_number' => '0241000001',
    ]);
    $client = User::factory()->client()->create();
    $order = Order::factory()->create([
        'client_id' => $client->id,
        'designer_id' => $designer->id,
        'status' => OrderStatus::Confirmed,
        'confirmed_price' => 50_000,
    ]);

    return Payment::factory()->create([
        'order_id' => $order->id,
        'payer_id' => $client->id,
        'amount' => 10_000,
        'nidlo_margin_pesewas' => 200,
        'total_charged_pesewas' => 10_200,
        'type' => PaymentType::Balance,
        'method' => PaymentMethod::MomoMtn,
        'status' => PaymentStatus::Success,
        'provider' => PaymentProvider::Moolre,
        'reference' => 'NIDLO-test-'.uniqid(),
    ]);
}

beforeEach(function () {
    config(['fees.auto_payout' => true]);

    $this->moolreMock = Mockery::mock(MoolreService::class);
    $this->moolreMock->shouldReceive('provider')->andReturn(PaymentProvider::Moolre)->byDefault();
    $this->moolreMock->shouldReceive('supportsMethod')->andReturn(true)->byDefault();
    $this->moolreMock->shouldReceive('checkAccountBalance')->andReturn(1_000_000)->byDefault();

    $this->paystackMock = Mockery::mock(PaystackService::class);
    $this->paystackMock->shouldReceive('provider')->andReturn(PaymentProvider::Paystack)->byDefault();
    $this->paystackMock->shouldReceive('supportsMethod')->andReturn(true)->byDefault();

    app()->instance(MoolreService::class, $this->moolreMock);
    app()->instance(PaystackService::class, $this->paystackMock);
    app()->instance(PaymentGatewayManager::class, new PaymentGatewayManager(
        moolre: $this->moolreMock,
        paystack: $this->paystackMock,
    ));
});

it('listener dispatches the queued job instead of running synchronously', function () {
    Bus::fake();
    $payment = ppjMakePayment();

    event(new \App\Events\PaymentStatusChanged($payment, PaymentStatus::Pending));

    Bus::assertDispatched(ProcessPayoutJob::class, fn ($job) => $job->paymentId === $payment->id);
});

it('listener does NOT dispatch the job for non-success payments', function () {
    Bus::fake();
    $payment = ppjMakePayment();
    $payment->update(['status' => PaymentStatus::Failed]);

    event(new \App\Events\PaymentStatusChanged($payment, PaymentStatus::Pending));

    Bus::assertNotDispatched(ProcessPayoutJob::class);
});

it('successful transfer creates a Payout in processing state', function () {
    $this->moolreMock->shouldReceive('initiateTransfer')->andReturn(new GatewayResponse(
        success: true,
        message: 'queued',
        provider: PaymentProvider::Moolre,
        providerReference: 'moolre-tx-1',
        providerStatus: 'pending',
        data: [],
    ));

    $payment = ppjMakePayment();
    (new ProcessPayoutJob($payment->id))->handle(app(\App\Services\Payment\PayoutService::class));

    $payout = Payout::firstWhere('payment_id', $payment->id);
    expect($payout)->not->toBeNull()
        ->and($payout->status)->toBe(PayoutStatus::Processing)
        ->and($payout->provider_reference)->toBe('moolre-tx-1');
});

it('skips the retry queue on a PERMANENT gateway failure (calls $this->fail)', function () {
    // AIN04 = Moolre Transfer API not activated. No number of
    // retries fixes this; admin must enable the API or refund.
    $this->moolreMock->shouldReceive('initiateTransfer')->once()->andReturn(GatewayResponse::failed(
        PaymentProvider::Moolre,
        'Authentication Error, API Access not activated.',
        ['code' => 'AIN04'],
    ));
    $this->paystackMock->shouldNotReceive('initiateTransfer');

    $payment = ppjMakePayment();

    // The job catches PermanentPayoutFailure internally and calls
    // $this->fail() so the queue does NOT throw out of handle().
    // The payout row still ends up Failed for ops visibility.
    (new ProcessPayoutJob($payment->id))->handle(app(\App\Services\Payment\PayoutService::class));

    $payout = Payout::firstWhere('payment_id', $payment->id);
    expect($payout->status)->toBe(PayoutStatus::Failed)
        ->and($payout->metadata['is_permanent_failure'] ?? false)->toBeTrue();
});

it('routes the payout through the SAME gateway the payment landed in (no fallback)', function () {
    // Payment is Paystack-provider; payout must go through Paystack
    // even though Moolre is the primary gateway. Moolre must NOT be
    // called.
    $this->moolreMock->shouldNotReceive('initiateTransfer');
    $this->paystackMock->shouldReceive('initiateTransfer')->once()->andReturn(new GatewayResponse(
        success: true,
        message: 'queued',
        provider: PaymentProvider::Paystack,
        providerReference: 'paystack-tx-1',
        providerStatus: 'pending',
        data: [],
    ));

    $payment = ppjMakePayment();
    $payment->update(['provider' => PaymentProvider::Paystack]);

    (new ProcessPayoutJob($payment->id))->handle(app(\App\Services\Payment\PayoutService::class));

    $payout = Payout::firstWhere('payment_id', $payment->id);
    expect($payout->provider)->toBe(PaymentProvider::Paystack);
});

it('throws on transfer failure so the queue retries', function () {
    // Same-gateway rule: payout uses the payment's provider only,
    // no auto-fallback to Paystack. Paystack must NOT be called.
    $this->moolreMock->shouldReceive('initiateTransfer')->once()->andReturn(GatewayResponse::failed(
        PaymentProvider::Moolre,
        'TIMEOUT',
    ));
    $this->paystackMock->shouldNotReceive('initiateTransfer');

    $payment = ppjMakePayment();

    expect(fn () => (new ProcessPayoutJob($payment->id))
        ->handle(app(\App\Services\Payment\PayoutService::class)))
        ->toThrow(\RuntimeException::class, 'Gateway transfer failed: TIMEOUT');

    // Wallet was reversed, row is marked failed for ops visibility, last_error captured.
    $payout = Payout::firstWhere('payment_id', $payment->id);
    expect($payout->status)->toBe(PayoutStatus::Failed)
        ->and($payout->last_error)->toBe('TIMEOUT');
});

it('throws on insufficient gateway balance so the queue retries later', function () {
    $this->moolreMock->shouldReceive('checkAccountBalance')->andReturn(50); // 50 pesewas, way short
    $this->moolreMock->shouldNotReceive('initiateTransfer');

    $payment = ppjMakePayment();

    expect(fn () => (new ProcessPayoutJob($payment->id))
        ->handle(app(\App\Services\Payment\PayoutService::class)))
        ->toThrow(\RuntimeException::class, 'Insufficient gateway balance');
});

it('is idempotent: re-running with an existing Success payout returns early', function () {
    $this->moolreMock->shouldReceive('initiateTransfer')->never();

    $payment = ppjMakePayment();
    Payout::create([
        'payment_id' => $payment->id,
        'designer_id' => $payment->order->designer_id,
        'order_id' => $payment->order_id,
        'gross_amount' => 10_000,
        'platform_fee' => 1_000,
        'fee_rate' => 10,
        'net_amount' => 9_000,
        'provider' => PaymentProvider::Moolre,
        'status' => PayoutStatus::Success,
        'reference' => 'PAYOUT-existing',
    ]);

    (new ProcessPayoutJob($payment->id))->handle(app(\App\Services\Payment\PayoutService::class));

    expect(Payout::where('payment_id', $payment->id)->count())->toBe(1);
});
