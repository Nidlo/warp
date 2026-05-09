<?php

declare(strict_types=1);

use App\Enums\PaymentProvider;
use App\Enums\PaymentStatus;
use App\Events\PaymentStatusChanged;
use App\Listeners\ProcessInstantPayout;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Payout;
use App\Models\User;
use App\Services\Payment\FeeService;
use App\Services\Payment\MoolreService;
use App\Services\Payment\PaymentGatewayManager;
use App\Services\Payment\PayoutService;
use App\Services\Payment\PaystackService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;

uses(RefreshDatabase::class);

/**
 * Listener-level safety rails for ProcessInstantPayout. These tests
 * complement PayoutServiceTest (which exercises the full ledger flow)
 * by pinning the branches that gate whether the service is even called:
 *
 * - status guard (only Success → process; Pending/Failed/Refunded → no-op)
 * - exception swallowing (PayoutService crash must NOT propagate into
 *   the webhook controller and 500 the caller — payment-success state
 *   is more important than payout success)
 * - service-level early returns (auto_payout=false, existingPayout
 *   idempotency, net <= 0) — verified end-to-end through the listener
 *   so a future refactor moving any of those guards can't silently
 *   break payment correctness
 */
function makeSuccessfulPayment(): Payment
{
    $designer = User::factory()->create(['phone' => '+233241234567']);
    $client = User::factory()->create();
    $order = Order::factory()->create([
        'designer_id' => $designer->id,
        'client_id' => $client->id,
        'confirmed_price' => 50000,
    ]);

    return Payment::factory()->create([
        'order_id' => $order->id,
        'payer_id' => $client->id,
        'amount' => 25000,
        'status' => PaymentStatus::Success,
        'provider' => PaymentProvider::Moolre,
    ]);
}

beforeEach(function () {
    config(['fees.auto_payout' => true]);

    $this->moolreMock = Mockery::mock(MoolreService::class);
    $this->moolreMock->shouldReceive('provider')->andReturn(PaymentProvider::Moolre)->byDefault();
    $this->moolreMock->shouldReceive('supportsMethod')->andReturn(true)->byDefault();

    $this->paystackMock = Mockery::mock(PaystackService::class);
    $this->paystackMock->shouldReceive('provider')->andReturn(PaymentProvider::Paystack)->byDefault();

    $this->app->instance(MoolreService::class, $this->moolreMock);
    $this->app->instance(PaystackService::class, $this->paystackMock);

    $gatewayManager = new PaymentGatewayManager(
        moolre: $this->moolreMock,
        paystack: $this->paystackMock,
    );
    $this->app->instance(PaymentGatewayManager::class, $gatewayManager);
});

it('does not call PayoutService when payment status is Pending', function () {
    $payment = makeSuccessfulPayment();
    $payment->status = PaymentStatus::Pending;

    $payoutServiceMock = Mockery::mock(PayoutService::class);
    $payoutServiceMock->shouldNotReceive('processInstantPayout');

    (new ProcessInstantPayout($payoutServiceMock))->handle(
        new PaymentStatusChanged($payment),
    );

    expect(Payout::count())->toBe(0);
});

it('does not call PayoutService when payment status is Failed', function () {
    $payment = makeSuccessfulPayment();
    $payment->status = PaymentStatus::Failed;

    $payoutServiceMock = Mockery::mock(PayoutService::class);
    $payoutServiceMock->shouldNotReceive('processInstantPayout');

    (new ProcessInstantPayout($payoutServiceMock))->handle(
        new PaymentStatusChanged($payment),
    );

    expect(Payout::count())->toBe(0);
});

it('does not call PayoutService when payment status is Refunded', function () {
    $payment = makeSuccessfulPayment();
    $payment->status = PaymentStatus::Refunded;

    $payoutServiceMock = Mockery::mock(PayoutService::class);
    $payoutServiceMock->shouldNotReceive('processInstantPayout');

    (new ProcessInstantPayout($payoutServiceMock))->handle(
        new PaymentStatusChanged($payment),
    );

    expect(Payout::count())->toBe(0);
});

it('swallows PayoutService exceptions and logs them (payment success must not be blocked)', function () {
    $payment = makeSuccessfulPayment();

    $payoutServiceMock = Mockery::mock(PayoutService::class);
    $payoutServiceMock->shouldReceive('processInstantPayout')
        ->once()
        ->andThrow(new \RuntimeException('gateway down'));

    Log::spy();

    // Crucially: the listener must NOT re-throw — the webhook handler
    // is the caller and a payout failure should never 500 a webhook.
    expect(fn () => (new ProcessInstantPayout($payoutServiceMock))
        ->handle(new PaymentStatusChanged($payment))
    )->not->toThrow(\Throwable::class);

    Log::shouldHaveReceived('error')
        ->with('Instant payout processing failed', Mockery::on(
            fn ($ctx) => ($ctx['payment_id'] ?? null) === $payment->id
                && str_contains($ctx['error'] ?? '', 'gateway down')
        ));
});

it('skips end-to-end when fees.auto_payout is disabled', function () {
    config(['fees.auto_payout' => false]);
    $payment = makeSuccessfulPayment();

    $listener = app(ProcessInstantPayout::class);
    $listener->handle(new PaymentStatusChanged($payment));

    expect(Payout::where('payment_id', $payment->id)->count())->toBe(0);
});

it('returns the existing payout idempotently when the same payment fires twice', function () {
    $payment = makeSuccessfulPayment();

    // Pre-existing payout for this payment (e.g. an earlier replay already
    // succeeded) — second listener call must be a no-op, not a double-charge.
    $existing = Payout::factory()->create([
        'payment_id' => $payment->id,
        'designer_id' => $payment->order->designer_id,
        'order_id' => $payment->order_id,
        'net_amount' => 22500,
    ]);

    $listener = app(ProcessInstantPayout::class);
    $listener->handle(new PaymentStatusChanged($payment));

    // Still only the original payout — no new one created.
    expect(Payout::where('payment_id', $payment->id)->count())->toBe(1)
        ->and(Payout::where('payment_id', $payment->id)->first()->id)->toBe($existing->id);
});

it('skips when the calculated net amount is zero (fee >= gross)', function () {
    $payment = makeSuccessfulPayment();

    // Set a 100% fee — net is zero. The listener should refuse to
    // create a payout rather than transferring nothing through the
    // ledger (which would burn a transaction round-trip for nothing).
    config(['fees.default_rate' => 100, 'fees.minimum_pesewas' => 0]);

    $payoutService = new PayoutService(app(PaymentGatewayManager::class), new FeeService);
    $listener = new ProcessInstantPayout($payoutService);

    Log::spy();
    $listener->handle(new PaymentStatusChanged($payment));

    expect(Payout::where('payment_id', $payment->id)->count())->toBe(0);
    Log::shouldHaveReceived('warning')
        ->with('Payout: net amount is zero or negative', Mockery::any());
});
