<?php

declare(strict_types=1);

use App\Enums\OrderStatus;
use App\Enums\PaymentProvider;
use App\Enums\PaymentStatus;
use App\Models\Order;
use App\Models\Payment;
use App\Models\User;
use App\Services\Payment\GatewayResponse;
use App\Services\Payment\MoolreService;
use App\Services\Payment\PaymentGatewayManager;
use App\Services\Payment\PaymentService;
use App\Services\Payment\PaystackService;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->moolre = Mockery::mock(MoolreService::class);
    $this->moolre->shouldReceive('provider')->andReturn(PaymentProvider::Moolre)->byDefault();
    $this->moolre->shouldReceive('supportsMethod')->andReturn(true)->byDefault();
    $this->moolre->shouldNotReceive('initiateRefund');

    $paystack = Mockery::mock(PaystackService::class);
    $paystack->shouldReceive('provider')->andReturn(PaymentProvider::Paystack)->byDefault();

    $this->app->forgetInstance(PaymentGatewayManager::class);
    $this->app->instance(PaymentGatewayManager::class, new PaymentGatewayManager($this->moolre, $paystack));
});

function moolrePaidPayment(array $metadata = ['payer_msisdn' => '233501234567']): Payment
{
    $client = User::factory()->client()->create(['first_name' => 'Ama', 'last_name' => 'Owusu']);
    $order = Order::factory()->create([
        'client_id' => $client->id,
        'status' => OrderStatus::Confirmed,
        'confirmed_price' => 50_000,
    ]);

    return Payment::factory()->deposit()->moolre()->success()->create([
        'order_id' => $order->id,
        'payer_id' => $client->id,
        'amount' => 25_000,
        'total_charged_pesewas' => 25_750,
        'metadata' => $metadata,
    ]);
}

function transferResponse(string $providerStatus): GatewayResponse
{
    return new GatewayResponse(
        success: true,
        message: 'Transfer initiated',
        provider: PaymentProvider::Moolre,
        providerStatus: $providerStatus,
    );
}

it('sends a Moolre refund back to the paying number for everything charged', function () {
    $payment = moolrePaidPayment();

    $this->moolre->shouldReceive('initiateTransfer')
        ->once()
        ->withArgs(fn (string $ref, int $amount, string $phone, string $network) => str_starts_with($ref, 'REFUND-')
            && $amount === 25_750
            && $phone === '233501234567'
            && $network === 'telecel')
        ->andReturn(transferResponse('success'));

    $refunded = app(PaymentService::class)->initiateRefund($payment);

    expect($refunded->status)->toBe(PaymentStatus::Refunded)
        ->and($refunded->refunded_at)->not->toBeNull()
        ->and($refunded->metadata['refunded_amount_pesewas'])->toBe(25_750)
        ->and($refunded->refundAttempt())->toBeNull();
});

it('caps a partial refund at what the payer was charged', function () {
    $payment = moolrePaidPayment();

    $this->moolre->shouldReceive('initiateTransfer')
        ->once()
        ->withArgs(fn (string $ref, int $amount) => $amount === 25_750)
        ->andReturn(transferResponse('success'));

    app(PaymentService::class)->initiateRefund($payment, 99_999);
});

it('holds an unknown refund outcome and never sends it twice', function () {
    $payment = moolrePaidPayment();

    $this->moolre->shouldReceive('initiateTransfer')
        ->once()
        ->andReturn(GatewayResponse::unknown(PaymentProvider::Moolre, 'Transfer status unknown.'));

    $service = app(PaymentService::class);
    $first = $service->initiateRefund($payment);
    $second = $service->initiateRefund($first);

    expect($second->status)->toBe(PaymentStatus::Success)
        ->and($second->refundIsProcessing())->toBeTrue()
        ->and($second->refundAttempt()['reference'])->toStartWith('REFUND-');
});

it('treats a pending transfer as awaiting confirmation', function () {
    $payment = moolrePaidPayment();
    $this->moolre->shouldReceive('initiateTransfer')->once()->andReturn(transferResponse('pending'));

    $result = app(PaymentService::class)->initiateRefund($payment);

    expect($result->status)->toBe(PaymentStatus::Success)
        ->and($result->refundIsProcessing())->toBeTrue();
});

it('records a rejected refund so it can be tried again', function () {
    $payment = moolrePaidPayment();
    $this->moolre->shouldReceive('initiateTransfer')
        ->twice()
        ->andReturn(
            GatewayResponse::failed(PaymentProvider::Moolre, 'Insufficient balance.'),
            transferResponse('success'),
        );

    $service = app(PaymentService::class);
    $failed = $service->initiateRefund($payment);

    expect($failed->status)->toBe(PaymentStatus::Success)
        ->and($failed->refundAttempt()['status'])->toBe('failed')
        ->and($failed->refundAttempt()['message'])->toBe('Insufficient balance.');

    expect($service->initiateRefund($failed)->status)->toBe(PaymentStatus::Refunded);
});

it('refuses to refund when no paying number was recorded', function () {
    $payment = moolrePaidPayment(metadata: []);
    $this->moolre->shouldNotReceive('initiateTransfer');

    $result = app(PaymentService::class)->initiateRefund($payment);

    expect($result->status)->toBe(PaymentStatus::Success)
        ->and($result->refundAttempt()['status'])->toBe('failed');
});

it('lets finance settle a processing refund either way', function () {
    $service = app(PaymentService::class);
    $attempt = ['refund_attempt' => ['status' => 'processing', 'reference' => 'REFUND-a', 'amount' => 25_750]];

    $sent = $service->confirmRefundSent(moolrePaidPayment($attempt));
    expect($sent->status)->toBe(PaymentStatus::Refunded)
        ->and($sent->metadata['refunded_amount_pesewas'])->toBe(25_750);

    $notSent = $service->markRefundNotSent(moolrePaidPayment($attempt));
    expect($notSent->status)->toBe(PaymentStatus::Success)
        ->and($notSent->refundAttempt()['status'])->toBe('failed');
});

it('records the paying number when Moolre confirms a payment', function () {
    $client = User::factory()->client()->create();
    $order = Order::factory()->create(['client_id' => $client->id, 'status' => OrderStatus::Confirmed, 'confirmed_price' => 50_000]);
    $payment = Payment::factory()->deposit()->moolre()->create([
        'order_id' => $order->id,
        'payer_id' => $client->id,
        'amount' => 25_000,
        'status' => PaymentStatus::Pending,
    ]);

    app(PaymentService::class)->handlePaymentSuccess($payment->reference, [
        'txstatus' => 1,
        'payer' => '233241234567',
        'transactionid' => 'MR-1',
        'amount' => '250.00',
        'value' => '250.00',
    ]);

    expect($payment->fresh()->metadata['payer_msisdn'])->toBe('233241234567');
});
