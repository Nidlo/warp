<?php

declare(strict_types=1);

use App\Enums\OrderStatus;
use App\Enums\PaymentProvider;
use App\Enums\PaymentStatus;
use App\Events\PaymentStatusChanged;
use App\Models\DesignerProfile;
use App\Models\Order;
use App\Models\Payment;
use App\Models\User;
use App\Services\Payment\GatewayResponse;
use App\Services\Payment\MoolreService;
use App\Services\Payment\PaymentGatewayManager;
use App\Services\Payment\PaymentService;
use App\Services\Payment\PaystackService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;

uses(RefreshDatabase::class);

/**
 * BE-NIDLO-PAY-M2 - late-success auto-refund.
 *
 * Scenario the test guards against: a user starts a Moolre USSD push or
 * Paystack OTP, takes >6 minutes, expireStalePendingPayments sweeps their
 * payment to Failed/expired. They then complete the payment on their
 * phone. The gateway debits them and sends us a `success` webhook. Without
 * this branch, we'd reject the transition (canTransition Failed→Success is
 * false) and silently retain the funds - the user has paid for nothing.
 *
 * With this branch, we auto-call gateway refund + tag metadata for finance
 * + leave status Failed (so the order flow doesn't accidentally restart) +
 * do NOT dispatch PaymentStatusChanged (so the instant-payout listener
 * can't credit the designer for a payment we're rolling back).
 */
function makeExpiredPayment(PaymentProvider $provider = PaymentProvider::Moolre): Payment
{
    $client = User::factory()->client()->create();
    $designer = User::factory()->designer()->create();
    DesignerProfile::factory()->create(['user_id' => $designer->id]);

    $order = Order::factory()->create([
        'client_id' => $client->id,
        'designer_id' => $designer->id,
        'status' => OrderStatus::Confirmed,
        'confirmed_price' => 50000,
    ]);

    $factory = Payment::factory()->deposit();
    $factory = $provider === PaymentProvider::Moolre ? $factory->moolre() : $factory->paystack();

    return $factory->create([
        'order_id' => $order->id,
        'payer_id' => $client->id,
        'amount' => 25000,
        'status' => PaymentStatus::Failed,
        'provider_status' => 'expired',
    ]);
}

beforeEach(function () {
    Event::fake([PaymentStatusChanged::class]);

    $this->moolreMock = Mockery::mock(MoolreService::class);
    $this->moolreMock->shouldReceive('provider')->andReturn(PaymentProvider::Moolre)->byDefault();
    $this->moolreMock->shouldReceive('supportsMethod')->andReturn(true)->byDefault();
    $this->app->instance(MoolreService::class, $this->moolreMock);

    $this->paystackMock = Mockery::mock(PaystackService::class);
    $this->paystackMock->shouldReceive('provider')->andReturn(PaymentProvider::Paystack)->byDefault();
    $this->paystackMock->shouldReceive('supportsMethod')->andReturn(true)->byDefault();
    $this->app->instance(PaystackService::class, $this->paystackMock);

    // PaymentGatewayManager is a singleton that captures Moolre/Paystack
    // refs in its constructor. Forget any previously-resolved instance so
    // it rebuilds with our mocks, then re-bind it explicitly.
    $this->app->forgetInstance(PaymentGatewayManager::class);
    $this->app->instance(
        PaymentGatewayManager::class,
        new PaymentGatewayManager($this->moolreMock, $this->paystackMock),
    );
});

it('auto-refunds a late success on a locally-expired Moolre payment', function () {
    $payment = makeExpiredPayment(PaymentProvider::Moolre);

    // Moolre has no refund API: the money goes back to the paying number.
    $this->moolreMock->shouldReceive('initiateTransfer')
        ->once()
        ->withArgs(fn (string $reference, int $amount, string $phone) => str_starts_with($reference, 'REFUND-')
            && $amount === $payment->refundableAmount()
            && $phone === '233241234567')
        ->andReturn(new GatewayResponse(
            success: true,
            message: 'Transfer initiated',
            provider: PaymentProvider::Moolre,
            providerStatus: 'success',
        ));

    $service = app(PaymentService::class);
    $result = $service->handlePaymentSuccess($payment->reference, [
        'transactionid' => 'late-tx-9999',
        'txstatus' => 1,
        'payer' => '233241234567',
    ]);

    expect($result)->not->toBeNull();
    $payment->refresh();

    expect($payment->status)->toBe(PaymentStatus::Failed)
        ->and($payment->provider_status)->toBe('expired');

    $audit = $payment->metadata['late_success_auto_refund'] ?? null;
    expect($audit)->not->toBeNull()
        ->and($audit['refund_succeeded'])->toBeTrue()
        ->and($audit['event_id'])->toBe('late-tx-9999')
        ->and($audit['triggered_at'])->toBeString();

    Event::assertNotDispatched(PaymentStatusChanged::class);
});

it('logs and tags metadata when the auto-refund itself fails', function () {
    $payment = makeExpiredPayment(PaymentProvider::Moolre);

    $this->moolreMock->shouldReceive('initiateTransfer')
        ->once()
        ->andReturn(GatewayResponse::failed(PaymentProvider::Moolre, 'Transfer rejected manually by the gateway.'));

    $service = app(PaymentService::class);
    $service->handlePaymentSuccess($payment->reference, [
        'transactionid' => 'late-tx-fail',
        'txstatus' => 1,
        'payer' => '233241234567',
    ]);

    $payment->refresh();
    expect($payment->status)->toBe(PaymentStatus::Failed);

    $audit = $payment->metadata['late_success_auto_refund'];
    expect($audit['refund_succeeded'])->toBeFalse()
        ->and($audit['gateway_message'])->toContain('manually');

    Event::assertNotDispatched(PaymentStatusChanged::class);
});

it('does NOT auto-refund a real-failure payment (provider reported failure, not expired)', function () {
    $payment = makeExpiredPayment(PaymentProvider::Moolre);
    $payment->update(['provider_status' => 'declined']);

    $this->moolreMock->shouldNotReceive('initiateTransfer');

    $service = app(PaymentService::class);
    $result = $service->handlePaymentSuccess($payment->reference, [
        'transactionid' => 'tx-suspicious',
        'txstatus' => 1,
    ]);

    expect($result)->not->toBeNull();
    $payment->refresh();

    expect($payment->status)->toBe(PaymentStatus::Failed)
        ->and($payment->metadata['late_success_auto_refund'] ?? null)->toBeNull();

    Event::assertNotDispatched(PaymentStatusChanged::class);
});

it('routes Paystack auto-refund through the Paystack gateway, not Moolre', function () {
    $payment = makeExpiredPayment(PaymentProvider::Paystack);

    $this->moolreMock->shouldNotReceive('initiateTransfer');
    $this->paystackMock->shouldReceive('initiateRefund')
        ->once()
        ->with($payment->reference, null)
        ->andReturn(new GatewayResponse(
            success: true,
            message: 'Refund queued',
            provider: PaymentProvider::Paystack,
            data: ['refund_id' => 'rfn_pstk_xyz'],
        ));

    app(PaymentService::class)->handlePaymentSuccess($payment->reference, [
        'id' => 'pstk-evt-late',
        'reference' => $payment->reference,
        'status' => 'success',
    ]);

    $payment->refresh();
    expect($payment->metadata['late_success_auto_refund']['refund_succeeded'])->toBeTrue()
        ->and($payment->metadata['late_success_auto_refund']['event_id'])->toBe('pstk-evt-late');
});

it('does not auto-refund twice when the same late success replays', function () {
    $payment = makeExpiredPayment(PaymentProvider::Moolre);

    $this->moolreMock->shouldReceive('initiateTransfer')
        ->once()
        ->andReturn(new GatewayResponse(
            success: true,
            message: 'Transfer initiated',
            provider: PaymentProvider::Moolre,
            providerStatus: 'success',
        ));

    $service = app(PaymentService::class);
    $payload = ['transactionid' => 'replay-tx', 'txstatus' => 1, 'payer' => '233241234567'];

    $service->handlePaymentSuccess($payment->reference, $payload);
    $service->handlePaymentSuccess($payment->reference, $payload);

    $payment->refresh();
    expect($payment->metadata['late_success_auto_refund']['event_id'])->toBe('replay-tx');
});
