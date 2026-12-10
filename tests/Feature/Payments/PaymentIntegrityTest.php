<?php

declare(strict_types=1);

use App\Enums\OrderStatus;
use App\Enums\PaymentProvider;
use App\Enums\PaymentStatus;
use App\Models\DesignerProfile;
use App\Models\Order;
use App\Models\Payment;
use App\Models\User;
use App\Services\Payment\GatewayResponse;
use App\Services\Payment\MoolreService;
use App\Services\Payment\PaymentGatewayManager;
use App\Services\Payment\PaymentInitiationData;
use App\Services\Payment\PaymentService;
use App\Services\Payment\PaystackService;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/**
 * A payment only completes for the amount we asked for, the gateway always
 * reports back to us, closed orders take no money, and the agreed price
 * never drops below what was paid.
 */
function integrityOrder(OrderStatus $status = OrderStatus::Confirmed): Order
{
    $client = User::factory()->client()->create(['phone' => '+233241234567']);
    $designer = User::factory()->designer()->create();
    DesignerProfile::factory()->create(['user_id' => $designer->id, 'is_accepting_orders' => true]);

    return Order::factory()->create([
        'client_id' => $client->id,
        'designer_id' => $designer->id,
        'status' => $status,
        'confirmed_price' => 50000,
        'budget_min' => 30000,
        'budget_max' => 50000,
    ]);
}

function initiatePaymentMutation(): string
{
    return 'mutation ($input: InitiatePaymentInput!) {
        initiatePayment(input: $input) { payment { id status } }
    }';
}

beforeEach(function (): void {
    $this->moolre = Mockery::mock(MoolreService::class);
    $this->moolre->shouldReceive('provider')->andReturn(PaymentProvider::Moolre)->byDefault();
    $this->moolre->shouldReceive('supportsMethod')->andReturn(true)->byDefault();
    $this->paystack = Mockery::mock(PaystackService::class);
    $this->paystack->shouldReceive('provider')->andReturn(PaymentProvider::Paystack)->byDefault();
    $this->paystack->shouldReceive('supportsMethod')->andReturn(false)->byDefault();

    $manager = new PaymentGatewayManager($this->moolre, $this->paystack);
    $this->app->instance(PaymentGatewayManager::class, $manager);
    $this->app->instance(MoolreService::class, $this->moolre);

    config([
        'app.url' => 'https://api.nidlo.test',
        'app.frontend_url' => 'https://app.nidlo.test',
        'cors.allowed_origins' => ['https://app.nidlo.test'],
        'cors.allowed_origins_patterns' => [],
    ]);
});

it('does not complete a payment when the gateway reports a smaller amount', function (): void {
    $order = integrityOrder();
    $payment = Payment::factory()->create([
        'order_id' => $order->id,
        'payer_id' => $order->client_id,
        'amount' => 25000,
        'total_charged_pesewas' => 25500,
        'status' => PaymentStatus::Pending,
        'provider' => PaymentProvider::Moolre,
    ]);

    app(PaymentService::class)->handlePaymentSuccess($payment->reference, [
        'txstatus' => 1,
        'amount' => '2.55',
    ]);

    $payment->refresh();
    expect($payment->status)->toBe(PaymentStatus::Pending)
        ->and($payment->metadata['needs_review'])->toBeTrue()
        ->and($payment->metadata['amount_mismatch']['reported_pesewas'])->toBe(255);
});

it('does not complete a payment reported in another currency', function (): void {
    $order = integrityOrder();
    $payment = Payment::factory()->create([
        'order_id' => $order->id,
        'payer_id' => $order->client_id,
        'amount' => 25000,
        'status' => PaymentStatus::Pending,
        'provider' => PaymentProvider::Paystack,
    ]);

    app(PaymentService::class)->handlePaymentSuccess($payment->reference, [
        'amount' => 25000,
        'currency' => 'NGN',
    ]);

    expect($payment->fresh()->status)->toBe(PaymentStatus::Pending);
});

it('completes a payment when the reported amount matches the charge', function (): void {
    $order = integrityOrder();
    $payment = Payment::factory()->create([
        'order_id' => $order->id,
        'payer_id' => $order->client_id,
        'amount' => 25000,
        'total_charged_pesewas' => 25500,
        'status' => PaymentStatus::Pending,
        'provider' => PaymentProvider::Moolre,
    ]);

    app(PaymentService::class)->handlePaymentSuccess($payment->reference, [
        'txstatus' => 1,
        'amount' => '255.00',
        'currency' => 'GHS',
    ]);

    expect($payment->fresh()->status)->toBe(PaymentStatus::Success);
});

it('always points the gateway callback at our own webhook', function (): void {
    $order = integrityOrder();
    $captured = null;
    $this->moolre->shouldReceive('initializePayment')
        ->once()
        ->andReturnUsing(function (PaymentInitiationData $data) use (&$captured): GatewayResponse {
            $captured = $data;

            return new GatewayResponse(success: true, message: 'ok', provider: PaymentProvider::Moolre, providerStatus: 'pending');
        });

    $this->actingAs(User::find($order->client_id), 'sanctum')->postJson('/graphql', [
        'query' => initiatePaymentMutation(),
        'variables' => ['input' => [
            'orderId' => $order->id,
            'type' => 'deposit',
            'method' => 'momo_mtn',
            'callbackUrl' => 'https://evil.example/steal',
            'phone' => '0241234567',
        ]],
    ])->assertOk();

    expect($captured->callbackUrl)->toBe('https://api.nidlo.test/api/webhooks/moolre')
        // A foreign return URL is replaced with the order's own page.
        ->and($captured->redirectUrl)->toBe("https://app.nidlo.test/orders/{$order->id}/pay/callback");
});

it('keeps an allowed return URL', function (): void {
    $order = integrityOrder();
    $captured = null;
    $this->moolre->shouldReceive('initializePayment')
        ->once()
        ->andReturnUsing(function (PaymentInitiationData $data) use (&$captured): GatewayResponse {
            $captured = $data;

            return new GatewayResponse(success: true, message: 'ok', provider: PaymentProvider::Moolre, providerStatus: 'pending');
        });

    $this->actingAs(User::find($order->client_id), 'sanctum')->postJson('/graphql', [
        'query' => initiatePaymentMutation(),
        'variables' => ['input' => [
            'orderId' => $order->id,
            'type' => 'deposit',
            'method' => 'momo_mtn',
            'callbackUrl' => "https://app.nidlo.test/orders/{$order->id}/pay/callback?x=1",
            'phone' => '0241234567',
        ]],
    ])->assertOk();

    expect($captured->redirectUrl)->toBe("https://app.nidlo.test/orders/{$order->id}/pay/callback?x=1");
});

it('charges the surcharge-inclusive total when resuming an OTP payment', function (): void {
    $order = integrityOrder();
    Payment::factory()->create([
        'order_id' => $order->id,
        'payer_id' => $order->client_id,
        'amount' => 25000,
        'total_charged_pesewas' => 25500,
        'status' => PaymentStatus::Pending,
        'session_id' => 'session-1',
        'metadata' => ['requires_otp' => true],
    ]);
    $captured = null;
    $this->moolre->shouldReceive('initializePayment')
        ->once()
        ->andReturnUsing(function (PaymentInitiationData $data) use (&$captured): GatewayResponse {
            $captured = $data;

            return new GatewayResponse(success: true, message: 'ok', provider: PaymentProvider::Moolre, providerStatus: 'pending');
        });

    $this->actingAs(User::find($order->client_id), 'sanctum')->postJson('/graphql', [
        'query' => initiatePaymentMutation(),
        'variables' => ['input' => [
            'orderId' => $order->id,
            'type' => 'deposit',
            'method' => 'momo_mtn',
            'callbackUrl' => 'https://app.nidlo.test/x',
            'phone' => '0241234567',
            'otp' => '123456',
            'sessionId' => 'session-1',
        ]],
    ])->assertOk();

    expect($captured->amountInPesewas)->toBe(25500);
});

it('refuses payments on closed orders', function (OrderStatus $status): void {
    $order = integrityOrder($status);
    $this->moolre->shouldNotReceive('initializePayment');

    $response = $this->actingAs(User::find($order->client_id), 'sanctum')->postJson('/graphql', [
        'query' => initiatePaymentMutation(),
        'variables' => ['input' => [
            'orderId' => $order->id,
            'type' => 'deposit',
            'method' => 'momo_mtn',
            'callbackUrl' => 'https://app.nidlo.test/x',
            'phone' => '0241234567',
        ]],
    ]);

    expect($response->json('errors.0.extensions.validation.order'))->not->toBeNull();
})->with([OrderStatus::Cancelled, OrderStatus::Declined, OrderStatus::Paused]);

it('never lowers the agreed price below what the client has paid', function (): void {
    $order = integrityOrder();
    Payment::factory()->create([
        'order_id' => $order->id,
        'payer_id' => $order->client_id,
        'amount' => 25000,
        'status' => PaymentStatus::Success,
    ]);

    $response = $this->actingAs(User::find($order->designer_id), 'sanctum')->postJson('/graphql', [
        'query' => 'mutation ($input: UpdateOrderInput!) { updateOrder(input: $input) { id confirmedPrice } }',
        'variables' => ['input' => ['orderId' => $order->id, 'confirmedPrice' => 20000]],
    ]);

    expect($response->json('errors.0.extensions.validation.confirmedPrice'))->not->toBeNull()
        ->and($order->fresh()->confirmed_price)->toBe(50000);
});
