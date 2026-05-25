<?php

declare(strict_types=1);

use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentProvider;
use App\Enums\PaymentType;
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
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

function confirmedOrderForIdempotency(): Order
{
    $client = User::factory()->client()->create();
    $designer = User::factory()->designer()->create();
    DesignerProfile::factory()->create(['user_id' => $designer->id, 'is_accepting_orders' => true]);

    return Order::factory()->create([
        'client_id' => $client->id,
        'designer_id' => $designer->id,
        'status' => OrderStatus::Confirmed,
        'confirmed_price' => 50000,
        'budget_min' => 30000,
        'budget_max' => 50000,
    ]);
}

function makePaymentServiceForIdempotency(): PaymentService
{
    $moolre = Mockery::mock(MoolreService::class);
    $moolre->shouldReceive('provider')->andReturn(PaymentProvider::Moolre)->byDefault();
    $moolre->shouldReceive('supportsMethod')->andReturn(true)->byDefault();
    $moolre->shouldReceive('initializePayment')->andReturnUsing(fn () => new GatewayResponse(
        success: true,
        message: 'OK',
        provider: PaymentProvider::Moolre,
        providerReference: 'moolre-'.Str::random(8),
        providerStatus: 'pending',
        data: [],
    ))->byDefault();

    $paystack = Mockery::mock(PaystackService::class);
    $paystack->shouldReceive('provider')->andReturn(PaymentProvider::Paystack)->byDefault();
    $paystack->shouldReceive('supportsMethod')->andReturn(false)->byDefault();

    $manager = new PaymentGatewayManager($moolre, $paystack);

    return new PaymentService($manager, app(\App\Services\Payment\SurchargeService::class));
}

it('returns the same payment when the same idempotency key is submitted twice', function (): void {
    $order = confirmedOrderForIdempotency();
    /** @var User $payer */
    $payer = User::find($order->client_id);
    $key = (string) Str::uuid();
    $service = makePaymentServiceForIdempotency();

    $first = $service->initiatePayment(
        order: $order,
        payer: $payer,
        type: PaymentType::Deposit,
        method: PaymentMethod::MomoMtn,
        callbackUrl: 'https://example.com/callback',
        idempotencyKey: $key,
    );

    $second = $service->initiatePayment(
        order: $order,
        payer: $payer,
        type: PaymentType::Deposit,
        method: PaymentMethod::MomoMtn,
        callbackUrl: 'https://example.com/callback',
        idempotencyKey: $key,
    );

    expect($second->id)->toBe($first->id);
    expect(Payment::where('order_id', $order->id)->count())->toBe(1);
});

it('creates a fresh payment when a different idempotency key is used', function (): void {
    $order = confirmedOrderForIdempotency();
    /** @var User $payer */
    $payer = User::find($order->client_id);
    $service = makePaymentServiceForIdempotency();

    $service->initiatePayment(
        order: $order,
        payer: $payer,
        type: PaymentType::Deposit,
        method: PaymentMethod::MomoMtn,
        callbackUrl: 'https://example.com/callback',
        idempotencyKey: (string) Str::uuid(),
    );

    // Expire first payment so the second passes the pending-payment validation
    Payment::where('order_id', $order->id)->update(['status' => 'failed']);

    $service->initiatePayment(
        order: $order,
        payer: $payer,
        type: PaymentType::Deposit,
        method: PaymentMethod::MomoMtn,
        callbackUrl: 'https://example.com/callback',
        idempotencyKey: (string) Str::uuid(),
    );

    expect(Payment::where('order_id', $order->id)->count())->toBe(2);
});

it('stores the idempotency key on the payment record', function (): void {
    $order = confirmedOrderForIdempotency();
    /** @var User $payer */
    $payer = User::find($order->client_id);
    $key = (string) Str::uuid();
    $service = makePaymentServiceForIdempotency();

    $payment = $service->initiatePayment(
        order: $order,
        payer: $payer,
        type: PaymentType::Deposit,
        method: PaymentMethod::MomoMtn,
        callbackUrl: 'https://example.com/callback',
        idempotencyKey: $key,
    );

    expect($payment->idempotency_key)->toBe($key);
    expect(Payment::find($payment->id)->idempotency_key)->toBe($key);
});

it('dedupes through the initiatePayment GraphQL resolver on double-tap', function (): void {
    // Mock the gateway manager at the container level so the GraphQL resolver
    // path uses the same fake response. This proves the schema → resolver →
    // service wiring honours the idempotencyKey field end-to-end.
    $service = makePaymentServiceForIdempotency();
    app()->instance(PaymentService::class, $service);

    $order = confirmedOrderForIdempotency();
    $payer = User::find($order->client_id);
    $key = (string) Str::uuid();

    $mutation = <<<'GQL'
        mutation Init($input: InitiatePaymentInput!) {
            initiatePayment(input: $input) {
                payment { id reference }
            }
        }
    GQL;

    $variables = [
        'input' => [
            'orderId' => $order->id,
            'type' => 'deposit',
            'method' => 'momo_mtn',
            'callbackUrl' => 'https://example.com/cb',
            'idempotencyKey' => $key,
        ],
    ];

    $first = test()->actingAs($payer, 'sanctum')
        ->postJson('/graphql', ['query' => $mutation, 'variables' => $variables])
        ->assertOk();

    $second = test()->actingAs($payer, 'sanctum')
        ->postJson('/graphql', ['query' => $mutation, 'variables' => $variables])
        ->assertOk();

    $first->assertJsonMissingPath('errors');
    $second->assertJsonMissingPath('errors');

    expect($second->json('data.initiatePayment.payment.id'))
        ->toBe($first->json('data.initiatePayment.payment.id'));
    expect(Payment::where('order_id', $order->id)->count())->toBe(1);
});
