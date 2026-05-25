<?php

declare(strict_types=1);

use App\Enums\OrderStatus;
use App\Enums\PaymentProvider;
use App\Models\DesignerProfile;
use App\Models\Order;
use App\Models\Payment;
use App\Models\User;
use App\Services\Payment\GatewayResponse;
use App\Services\Payment\MoolreService;
use App\Services\Payment\PaystackService;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function createConfirmedOrderForPayment(?User $client = null, ?User $designer = null): Order
{
    $client ??= User::factory()->client()->create();
    $designer ??= User::factory()->designer()->create();
    DesignerProfile::factory()->create(['user_id' => $designer->id, 'is_accepting_orders' => true]);

    return Order::factory()->create([
        'client_id' => $client->id,
        'designer_id' => $designer->id,
        'status' => OrderStatus::Confirmed,
        'confirmed_price' => 50000, // 500 GHS
        'budget_min' => 30000,
        'budget_max' => 50000,
    ]);
}

beforeEach(function () {
    // Mock MoolreService (primary gateway) to avoid real API calls
    $this->moolreMock = Mockery::mock(MoolreService::class);
    $this->moolreMock->shouldReceive('provider')
        ->andReturn(PaymentProvider::Moolre)
        ->byDefault();
    $this->moolreMock->shouldReceive('supportsMethod')
        ->andReturn(true)
        ->byDefault();
    $this->moolreMock->shouldReceive('initializePayment')
        ->andReturn(new GatewayResponse(
            success: true,
            message: 'Payment prompt sent.',
            provider: PaymentProvider::Moolre,
            providerReference: 'moolre-tx-123',
            providerStatus: 'pending',
            data: [],
        ))
        ->byDefault();
    $this->moolreMock->shouldReceive('checkStatus')
        ->andReturn(new GatewayResponse(
            success: true,
            message: 'Status retrieved',
            provider: PaymentProvider::Moolre,
            providerReference: 'moolre-tx-123',
            providerStatus: 'success',
            data: ['txstatus' => 1],
        ))
        ->byDefault();
    $this->moolreMock->shouldReceive('initiateRefund')
        ->andReturn(new GatewayResponse(
            success: false,
            message: 'Moolre refunds must be processed manually.',
            provider: PaymentProvider::Moolre,
        ))
        ->byDefault();

    $this->app->instance(MoolreService::class, $this->moolreMock);

    // Mock PaystackService (fallback gateway)
    $this->paystackMock = Mockery::mock(PaystackService::class);
    $this->paystackMock->shouldReceive('provider')
        ->andReturn(PaymentProvider::Paystack)
        ->byDefault();
    $this->paystackMock->shouldReceive('supportsMethod')
        ->andReturn(true)
        ->byDefault();
    $this->paystackMock->shouldReceive('verifyWebhookSignature')
        ->andReturn(true)
        ->byDefault();
    $this->paystackMock->shouldReceive('verifyWebhook')
        ->andReturn(true)
        ->byDefault();
    $this->paystackMock->shouldReceive('initializePayment')
        ->andReturn(new GatewayResponse(
            success: true,
            message: 'Transaction initialized',
            provider: PaymentProvider::Paystack,
            authorizationUrl: 'https://checkout.paystack.com/test123',
            providerReference: 'test_access_code',
            providerStatus: 'pending',
            data: ['authorization_url' => 'https://checkout.paystack.com/test123'],
        ))
        ->byDefault();

    $this->app->instance(PaystackService::class, $this->paystackMock);

    // Rebind PaymentGatewayManager directly with the mocks. Without
    // this, the manager (declared as a singleton in PaymentService
    // Provider) can be resolved with the REAL gateways before the
    // app->instance calls above land, leaving subsequent tests
    // talking to the real Moolre + Paystack APIs.
    $this->app->instance(
        \App\Services\Payment\PaymentGatewayManager::class,
        new \App\Services\Payment\PaymentGatewayManager(
            moolre: $this->moolreMock,
            paystack: $this->paystackMock,
        ),
    );
});

// --- initiatePayment mutation ---

it('allows client to initiate deposit payment', function () {
    $client = User::factory()->client()->create();
    $order = createConfirmedOrderForPayment(client: $client);

    $response = $this->actingAs($client, 'sanctum')->postJson('/graphql', [
        'query' => '
            mutation ($input: InitiatePaymentInput!) {
                initiatePayment(input: $input) {
                    payment { id amount type method status reference provider }
                    authorizationUrl
                    isMomo
                    requiresOtp
                    sessionId
                }
            }
        ',
        'variables' => [
            'input' => [
                'orderId' => $order->id,
                'type' => 'deposit',
                'method' => 'momo_mtn',
                'callbackUrl' => 'http://localhost:3000/orders/'.$order->id.'/pay/callback',
                'phone' => '0241234567',
            ],
        ],
    ]);

    $response->assertOk()->assertJsonMissingPath('errors');
    $data = $response->json('data.initiatePayment');

    expect($data['payment']['amount'])->toBe(25000); // ceil(50000 / 2)
    expect($data['payment']['type'])->toBe('deposit');
    expect($data['payment']['method'])->toBe('momo_mtn');
    expect($data['payment']['status'])->toBe('pending');
    expect($data['payment']['provider'])->toBe('moolre');
    expect($data['isMomo'])->toBeTrue();
    expect($data['requiresOtp'])->toBeFalse();

    $this->assertDatabaseHas('payments', [
        'order_id' => $order->id,
        'payer_id' => $client->id,
        'amount' => 25000,
        'type' => 'deposit',
        'status' => 'pending',
        'provider' => 'moolre',
    ]);
});

it('resumes an in-flight pending payment with its existing checkout URL instead of erroring out', function () {
    $client = User::factory()->client()->create();
    $order = createConfirmedOrderForPayment(client: $client);

    // Simulate a prior attempt that got an auth URL then the user
    // closed the gateway page and re-tapped Pay.
    $existing = \App\Models\Payment::factory()->create([
        'order_id' => $order->id,
        'payer_id' => $client->id,
        'amount' => 25000,
        'type' => \App\Enums\PaymentType::Deposit,
        'status' => \App\Enums\PaymentStatus::Pending,
        'provider' => \App\Enums\PaymentProvider::Moolre,
        'reference' => 'NIDLO-existing-resume',
        'metadata' => [
            'authorization_url' => 'https://pos.moolre.com/RESUMABLE',
        ],
        'created_at' => now()->subSeconds(30),
    ]);

    // Re-tap Pay - the gateway must NOT be called again (we're resuming).
    $this->moolreMock->shouldNotReceive('initializePayment');

    $response = $this->actingAs($client, 'sanctum')->postJson('/graphql', [
        'query' => '
            mutation ($input: InitiatePaymentInput!) {
                initiatePayment(input: $input) {
                    payment { id reference }
                    authorizationUrl
                }
            }
        ',
        'variables' => [
            'input' => [
                'orderId' => $order->id,
                'type' => 'deposit',
                'method' => 'momo_mtn',
                'callbackUrl' => 'http://localhost:3000/cb',
                'phone' => '0241234567',
            ],
        ],
    ]);

    $response->assertOk()->assertJsonMissingPath('errors');
    $data = $response->json('data.initiatePayment');

    expect($data['payment']['id'])->toBe($existing->id);
    expect($data['payment']['reference'])->toBe('NIDLO-existing-resume');
    expect($data['authorizationUrl'])->toBe('https://pos.moolre.com/RESUMABLE');
});

it('discards a pending row that has no auth URL and proceeds with a fresh attempt', function () {
    $client = User::factory()->client()->create();
    $order = createConfirmedOrderForPayment(client: $client);

    // Prior attempt that never got a URL - not resumable.
    $orphan = \App\Models\Payment::factory()->create([
        'order_id' => $order->id,
        'payer_id' => $client->id,
        'amount' => 25000,
        'type' => \App\Enums\PaymentType::Deposit,
        'status' => \App\Enums\PaymentStatus::Pending,
        'provider' => \App\Enums\PaymentProvider::Moolre,
        'reference' => 'NIDLO-orphan-no-url',
        'metadata' => [],
        'created_at' => now()->subSeconds(30),
    ]);

    $response = $this->actingAs($client, 'sanctum')->postJson('/graphql', [
        'query' => '
            mutation ($input: InitiatePaymentInput!) {
                initiatePayment(input: $input) {
                    payment { id reference }
                }
            }
        ',
        'variables' => [
            'input' => [
                'orderId' => $order->id,
                'type' => 'deposit',
                'method' => 'momo_mtn',
                'callbackUrl' => 'http://localhost:3000/cb',
                'phone' => '0241234567',
            ],
        ],
    ]);

    $response->assertOk()->assertJsonMissingPath('errors');

    // The orphan was marked Failed + a fresh row was created.
    $orphan->refresh();
    expect($orphan->status)->toBe(\App\Enums\PaymentStatus::Failed);
    expect($orphan->provider_status)->toBe('abandoned');

    $fresh = \App\Models\Payment::where('order_id', $order->id)
        ->where('id', '!=', $orphan->id)
        ->first();
    expect($fresh)->not->toBeNull();
});

it('allows per-installment payment via scheduleItemId (sections not full balance)', function () {
    $client = User::factory()->client()->create();
    $order = createConfirmedOrderForPayment(client: $client);

    // Three installments: 50% at confirmation, 30% when ready, 20% at delivery.
    $itemA = \App\Models\PaymentScheduleItem::factory()
        ->percent(5000, \App\Enums\PaymentScheduleStage::AtConfirmation)
        ->create(['order_id' => $order->id, 'position' => 0]);
    $itemB = \App\Models\PaymentScheduleItem::factory()
        ->percent(3000, \App\Enums\PaymentScheduleStage::AtFabricReady)
        ->create(['order_id' => $order->id, 'position' => 1]);
    \App\Models\PaymentScheduleItem::factory()
        ->percent(2000, \App\Enums\PaymentScheduleStage::AtDelivered)
        ->create(['order_id' => $order->id, 'position' => 2]);

    // Confirmed price = 50000 pesewas; installment A = 50% = 25000.
    expect($itemA->resolvePesewas(50000))->toBe(25000);
    expect($itemB->resolvePesewas(50000))->toBe(15000);

    // Pay JUST installment B (the middle one) directly.
    $response = $this->actingAs($client, 'sanctum')->postJson('/graphql', [
        'query' => '
            mutation ($input: InitiatePaymentInput!) {
                initiatePayment(input: $input) {
                    payment { id amount type status }
                }
            }
        ',
        'variables' => [
            'input' => [
                'orderId' => $order->id,
                'type' => 'balance',
                'method' => 'momo_mtn',
                'callbackUrl' => 'http://localhost:3000/cb',
                'phone' => '0241234567',
                'scheduleItemId' => $itemB->id,
            ],
        ],
    ]);

    $response->assertOk()->assertJsonMissingPath('errors');
    $payment = $response->json('data.initiatePayment.payment');

    // Amount is JUST the targeted installment, not the full balance (25000+15000+10000-25000).
    expect((int) $payment['amount'])->toBe(15000);

    $this->assertDatabaseHas('payments', [
        'id' => $payment['id'],
        'order_id' => $order->id,
        'schedule_item_id' => $itemB->id,
        'amount' => 15000,
    ]);
});

it('rejects scheduleItemId from a different order', function () {
    $client = User::factory()->client()->create();
    $order = createConfirmedOrderForPayment(client: $client);
    $otherOrder = createConfirmedOrderForPayment();

    $foreignItem = \App\Models\PaymentScheduleItem::factory()
        ->percent(5000, \App\Enums\PaymentScheduleStage::AtConfirmation)
        ->create(['order_id' => $otherOrder->id, 'position' => 0]);

    $response = $this->actingAs($client, 'sanctum')->postJson('/graphql', [
        'query' => '
            mutation ($input: InitiatePaymentInput!) {
                initiatePayment(input: $input) {
                    payment { id }
                }
            }
        ',
        'variables' => [
            'input' => [
                'orderId' => $order->id,
                'type' => 'balance',
                'method' => 'momo_mtn',
                'callbackUrl' => 'http://localhost:3000/cb',
                'scheduleItemId' => $foreignItem->id,
            ],
        ],
    ]);

    expect($response->json('errors.0.extensions.validation.scheduleItemId.0'))
        ->toContain('not part of this order');
});

it('allows card payment initiation', function () {
    // Card uses payment link flow - Moolre returns authorization_url
    $this->moolreMock->shouldReceive('initializePayment')
        ->andReturn(new GatewayResponse(
            success: true,
            message: 'Payment link generated.',
            provider: PaymentProvider::Moolre,
            authorizationUrl: 'https://pos.moolre.com/test123',
            providerReference: 'moolre-link-ref',
            providerStatus: 'pending',
            data: [],
        ));

    $client = User::factory()->client()->create();
    $order = createConfirmedOrderForPayment(client: $client);

    $response = $this->actingAs($client, 'sanctum')->postJson('/graphql', [
        'query' => '
            mutation ($input: InitiatePaymentInput!) {
                initiatePayment(input: $input) {
                    payment { id method provider }
                    authorizationUrl
                    isMomo
                    requiresOtp
                }
            }
        ',
        'variables' => [
            'input' => [
                'orderId' => $order->id,
                'type' => 'deposit',
                'method' => 'card',
                'callbackUrl' => 'http://localhost:3000/callback',
            ],
        ],
    ]);

    $response->assertOk()->assertJsonMissingPath('errors');
    $data = $response->json('data.initiatePayment');
    expect($data['payment']['method'])->toBe('card');
    expect($data['payment']['provider'])->toBe('moolre');
    expect($data['isMomo'])->toBeFalse();
    expect($data['authorizationUrl'])->toBe('https://pos.moolre.com/test123');
});

it('returns OTP requirement for first-time Moolre payer', function () {
    $this->moolreMock->shouldReceive('initializePayment')
        ->andReturn(new GatewayResponse(
            success: true,
            message: 'OTP verification required.',
            provider: PaymentProvider::Moolre,
            requiresOtp: true,
            sessionId: 'session-abc-123',
            data: ['code' => 'TP14'],
        ));

    $client = User::factory()->client()->create();
    $order = createConfirmedOrderForPayment(client: $client);

    $response = $this->actingAs($client, 'sanctum')->postJson('/graphql', [
        'query' => '
            mutation ($input: InitiatePaymentInput!) {
                initiatePayment(input: $input) {
                    payment { id status }
                    requiresOtp
                    sessionId
                }
            }
        ',
        'variables' => [
            'input' => [
                'orderId' => $order->id,
                'type' => 'deposit',
                'method' => 'momo_mtn',
                'callbackUrl' => 'http://localhost:3000/callback',
                'phone' => '0241234567',
            ],
        ],
    ]);

    $response->assertOk()->assertJsonMissingPath('errors');
    $data = $response->json('data.initiatePayment');
    expect($data['requiresOtp'])->toBeTrue();
    expect($data['sessionId'])->toBe('session-abc-123');
    expect($data['payment']['status'])->toBe('pending');
});

it('prevents duplicate deposit payment', function () {
    $client = User::factory()->client()->create();
    $order = createConfirmedOrderForPayment(client: $client);

    Payment::factory()->deposit()->success()->create([
        'order_id' => $order->id,
        'payer_id' => $client->id,
        'amount' => 25000,
    ]);

    $response = $this->actingAs($client, 'sanctum')->postJson('/graphql', [
        'query' => '
            mutation ($input: InitiatePaymentInput!) {
                initiatePayment(input: $input) { payment { id } }
            }
        ',
        'variables' => [
            'input' => [
                'orderId' => $order->id,
                'type' => 'deposit',
                'method' => 'momo_mtn',
                'callbackUrl' => 'http://localhost:3000/callback',
            ],
        ],
    ]);

    $response->assertOk();
    expect($response->json('errors'))->not->toBeNull();
    expect($response->json('errors.0.extensions.validation.payment.0'))
        ->toBe('Deposit has already been paid for this order.');
});

it('requires deposit before balance payment', function () {
    $client = User::factory()->client()->create();
    $order = createConfirmedOrderForPayment(client: $client);

    $response = $this->actingAs($client, 'sanctum')->postJson('/graphql', [
        'query' => '
            mutation ($input: InitiatePaymentInput!) {
                initiatePayment(input: $input) { payment { id } }
            }
        ',
        'variables' => [
            'input' => [
                'orderId' => $order->id,
                'type' => 'balance',
                'method' => 'momo_mtn',
                'callbackUrl' => 'http://localhost:3000/callback',
            ],
        ],
    ]);

    $response->assertOk();
    expect($response->json('errors'))->not->toBeNull();
    expect($response->json('errors.0.extensions.validation.payment.0'))
        ->toBe('Deposit must be paid before balance payment.');
});

it('prevents non-client from initiating payment', function () {
    $client = User::factory()->client()->create();
    $otherUser = User::factory()->client()->create();
    $order = createConfirmedOrderForPayment(client: $client);

    $response = $this->actingAs($otherUser, 'sanctum')->postJson('/graphql', [
        'query' => '
            mutation ($input: InitiatePaymentInput!) {
                initiatePayment(input: $input) { payment { id } }
            }
        ',
        'variables' => [
            'input' => [
                'orderId' => $order->id,
                'type' => 'deposit',
                'method' => 'card',
                'callbackUrl' => 'http://localhost:3000/callback',
            ],
        ],
    ]);

    $response->assertOk();
    expect($response->json('errors'))->not->toBeNull();
});

it('requires confirmed price before payment', function () {
    $client = User::factory()->client()->create();
    $designer = User::factory()->designer()->create();
    DesignerProfile::factory()->create(['user_id' => $designer->id]);

    $order = Order::factory()->create([
        'client_id' => $client->id,
        'designer_id' => $designer->id,
        'status' => OrderStatus::Pending,
        'confirmed_price' => null,
    ]);

    $response = $this->actingAs($client, 'sanctum')->postJson('/graphql', [
        'query' => '
            mutation ($input: InitiatePaymentInput!) {
                initiatePayment(input: $input) { payment { id } }
            }
        ',
        'variables' => [
            'input' => [
                'orderId' => $order->id,
                'type' => 'deposit',
                'method' => 'card',
                'callbackUrl' => 'http://localhost:3000/callback',
            ],
        ],
    ]);

    $response->assertOk();
    expect($response->json('errors'))->not->toBeNull();
});

// --- Payment gate: deposit required for production ---

it('blocks transition to fabric_ready without deposit (DEPOSIT_NOT_PAID)', function () {
    $designer = User::factory()->designer()->create();
    $order = createConfirmedOrderForPayment(designer: $designer);

    $response = $this->actingAs($designer, 'sanctum')->postJson('/graphql', [
        'query' => '
            mutation ($input: UpdateOrderStatusInput!) {
                updateOrderStatus(input: $input) { id status }
            }
        ',
        'variables' => [
            'input' => ['orderId' => $order->id, 'status' => 'fabric_ready'],
        ],
    ]);

    $response->assertOk();
    // Structured error code drives the FE confirm dialog instead of a
    // raw validation-bag toast (that's the whole point of the relax).
    expect($response->json('errors.0.extensions.code'))->toBe('DEPOSIT_NOT_PAID');
});

it('allows transition to fabric_ready without deposit when designer acknowledges', function () {
    // The override path: designer working off-platform / extending credit.
    // BE proceeds and records the override on the order_updates audit row.
    $designer = User::factory()->designer()->create();
    $order = createConfirmedOrderForPayment(designer: $designer);

    $response = $this->actingAs($designer, 'sanctum')->postJson('/graphql', [
        'query' => '
            mutation ($input: UpdateOrderStatusInput!) {
                updateOrderStatus(input: $input) { id status }
            }
        ',
        'variables' => [
            'input' => [
                'orderId' => $order->id,
                'status' => 'fabric_ready',
                'acceptUnpaidDeposit' => true,
            ],
        ],
    ]);

    $response->assertOk();
    $response->assertJsonMissingPath('errors');
    expect($response->json('data.updateOrderStatus.status'))->toBe('fabric_ready');

    $audit = $order->updates()->latest()->first();
    expect($audit->proceeded_without_deposit)->toBeTrue();
});

it('allows transition to fabric_ready with deposit paid', function () {
    $designer = User::factory()->designer()->create();
    $client = User::factory()->client()->create();
    $order = createConfirmedOrderForPayment(client: $client, designer: $designer);

    Payment::factory()->deposit()->success()->create([
        'order_id' => $order->id,
        'payer_id' => $client->id,
        'amount' => 25000,
    ]);

    $response = $this->actingAs($designer, 'sanctum')->postJson('/graphql', [
        'query' => '
            mutation ($input: UpdateOrderStatusInput!) {
                updateOrderStatus(input: $input) { id status }
            }
        ',
        'variables' => [
            'input' => ['orderId' => $order->id, 'status' => 'fabric_ready'],
        ],
    ]);

    $response->assertOk()->assertJsonMissingPath('errors');
    expect($response->json('data.updateOrderStatus.status'))->toBe('fabric_ready');
});

// --- paymentStatus query ---

it('returns payment status when polled', function () {
    $client = User::factory()->client()->create();
    $order = createConfirmedOrderForPayment(client: $client);
    $payment = Payment::factory()->deposit()->moolre()->create([
        'order_id' => $order->id,
        'payer_id' => $client->id,
    ]);

    // Mock Moolre status check to return success
    $this->moolreMock->shouldReceive('checkStatus')
        ->once()
        ->with($payment->reference)
        ->andReturn(new GatewayResponse(
            success: true,
            message: 'Status retrieved',
            provider: PaymentProvider::Moolre,
            providerReference: 'moolre-tx-456',
            providerStatus: 'success',
            data: ['txstatus' => 1],
        ));

    $response = $this->actingAs($client, 'sanctum')->postJson('/graphql', [
        'query' => '
            query ($reference: String!) {
                paymentStatus(reference: $reference) { id status paidAt provider }
            }
        ',
        'variables' => ['reference' => $payment->reference],
    ]);

    $response->assertOk()->assertJsonMissingPath('errors');
    expect($response->json('data.paymentStatus.status'))->toBe('success');
    expect($response->json('data.paymentStatus.paidAt'))->not->toBeNull();
    expect($response->json('data.paymentStatus.provider'))->toBe('moolre');
});

// --- orderPayments query ---

it('returns order payments for participants', function () {
    $client = User::factory()->client()->create();
    $order = createConfirmedOrderForPayment(client: $client);

    Payment::factory()->deposit()->success()->create([
        'order_id' => $order->id,
        'payer_id' => $client->id,
        'amount' => 25000,
    ]);

    $response = $this->actingAs($client, 'sanctum')->postJson('/graphql', [
        'query' => '
            query ($orderId: ID!) {
                orderPayments(orderId: $orderId) { id amount type status provider }
            }
        ',
        'variables' => ['orderId' => $order->id],
    ]);

    $response->assertOk()->assertJsonMissingPath('errors');
    $payments = $response->json('data.orderPayments');
    expect($payments)->toHaveCount(1);
    expect($payments[0]['amount'])->toBe(25000);
    expect($payments[0]['type'])->toBe('deposit');
    expect($payments[0]['status'])->toBe('success');
    expect($payments[0]['provider'])->toBe('moolre');
});

// --- Fallback to Paystack when Moolre fails ---

it('falls back to Paystack when Moolre fails', function () {
    $this->moolreMock->shouldReceive('initializePayment')
        ->once()
        ->andReturn(GatewayResponse::failed(
            PaymentProvider::Moolre,
            'Service unavailable.',
        ));

    $client = User::factory()->client()->create();
    $order = createConfirmedOrderForPayment(client: $client);

    $response = $this->actingAs($client, 'sanctum')->postJson('/graphql', [
        'query' => '
            mutation ($input: InitiatePaymentInput!) {
                initiatePayment(input: $input) {
                    payment { id status provider }
                    authorizationUrl
                }
            }
        ',
        'variables' => [
            'input' => [
                'orderId' => $order->id,
                'type' => 'deposit',
                'method' => 'momo_mtn',
                'callbackUrl' => 'http://localhost:3000/callback',
                'phone' => '0241234567',
            ],
        ],
    ]);

    $response->assertOk()->assertJsonMissingPath('errors');
    $data = $response->json('data.initiatePayment');
    expect($data['payment']['provider'])->toBe('paystack');
    expect($data['authorizationUrl'])->toBe('https://checkout.paystack.com/test123');
});
