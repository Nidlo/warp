<?php

declare(strict_types=1);

use App\Enums\OrderStatus;
use App\Models\Country;
use App\Models\DesignerProfile;
use App\Models\Order;
use App\Models\User;
use App\Services\Auth\AuthService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;

uses(RefreshDatabase::class);

beforeEach(function () {
    Cache::forget('active_countries');

    Country::create([
        'name' => 'Ghana',
        'iso2' => 'GH',
        'iso3' => 'GHA',
        'phone_code' => '233',
        'is_active' => true,
        'phone_digits' => 10,
        'phone_starts_with_zero' => true,
    ]);
});

function createDesignerUser(): User
{
    $user = User::factory()->designer()->create();
    DesignerProfile::factory()->create(['user_id' => $user->id, 'is_accepting_orders' => true]);

    return $user;
}

$internalOrderMutation = '
    mutation ($input: CreateInternalOrderInput!) {
        createInternalOrder(input: $input) {
            id
            status
            isInternal
            confirmedPrice
            clientId
            clientPhone
            clientName
            designerId
            hasLinkedClient
        }
    }
';

// --- createInternalOrder ---

it('allows designer to create an internal order without a client', function () use ($internalOrderMutation) {
    $designer = createDesignerUser();

    $response = $this->actingAs($designer, 'sanctum')->postJson('/graphql', [
        'query' => $internalOrderMutation,
        'variables' => [
            'input' => [
                'garmentType' => 'kaba_and_slit',
                'budgetMin' => 30000,
                'budgetMax' => 35000,
                'deadline' => now()->addDays(14)->toIso8601String(),
                'notes' => 'Walk-in client order',
            ],
        ],
    ]);

    $response->assertOk();
    $data = $response->json('data.createInternalOrder');
    expect($data['status'])->toBe('confirmed')
        ->and($data['isInternal'])->toBeTrue()
        ->and($data['confirmedPrice'])->toBe(35000) // budgetMax becomes confirmed price
        ->and($data['clientId'])->toBeNull()
        ->and($data['hasLinkedClient'])->toBeFalse()
        ->and($data['designerId'])->toBe($designer->id);
});

it('allows designer to create an internal order with client phone', function () use ($internalOrderMutation) {
    $designer = createDesignerUser();

    $response = $this->actingAs($designer, 'sanctum')->postJson('/graphql', [
        'query' => $internalOrderMutation,
        'variables' => [
            'input' => [
                'garmentType' => 'suit',
                'clientPhone' => '0241234567',
                'clientName' => 'Kwame Mensah',
                'budgetMin' => 45000,
                'budgetMax' => 50000,
                'deadline' => now()->addDays(21)->toIso8601String(),
            ],
        ],
    ]);

    $response->assertOk();
    $data = $response->json('data.createInternalOrder');
    expect($data['clientPhone'])->toBe('+233241234567')
        ->and($data['clientName'])->toBe('Kwame Mensah')
        ->and($data['clientId'])->toBeNull()
        ->and($data['hasLinkedClient'])->toBeFalse();
});

it('auto-links client when phone matches existing user', function () use ($internalOrderMutation) {
    $designer = createDesignerUser();
    $client = User::factory()->client()->create(['phone' => '+233241234567']);

    $response = $this->actingAs($designer, 'sanctum')->postJson('/graphql', [
        'query' => $internalOrderMutation,
        'variables' => [
            'input' => [
                'garmentType' => 'dress',
                'clientPhone' => '0241234567',
                'clientName' => 'Ama Serwah',
                'budgetMin' => 20000,
                'budgetMax' => 25000,
                'deadline' => now()->addDays(10)->toIso8601String(),
            ],
        ],
    ]);

    $response->assertOk();
    $data = $response->json('data.createInternalOrder');
    expect($data['clientId'])->toBe($client->id)
        ->and($data['hasLinkedClient'])->toBeTrue()
        ->and($data['clientPhone'])->toBe('+233241234567');
});

it('prevents non-designer from creating an internal order', function () use ($internalOrderMutation) {
    $client = User::factory()->client()->create();

    $response = $this->actingAs($client, 'sanctum')->postJson('/graphql', [
        'query' => $internalOrderMutation,
        'variables' => [
            'input' => [
                'garmentType' => 'shirt',
                'budgetMin' => 15000,
                'budgetMax' => 15000,
                'deadline' => now()->addDays(7)->toIso8601String(),
            ],
        ],
    ]);

    $response->assertOk();
    expect($response->json('errors'))->not->toBeNull()
        ->and($response->json('data.createInternalOrder'))->toBeNull();
});

it('creates an audit trail entry on internal order creation', function () use ($internalOrderMutation) {
    $designer = createDesignerUser();

    $response = $this->actingAs($designer, 'sanctum')->postJson('/graphql', [
        'query' => $internalOrderMutation,
        'variables' => [
            'input' => [
                'garmentType' => 'agbada',
                'budgetMin' => 70000,
                'budgetMax' => 80000,
                'deadline' => now()->addDays(30)->toIso8601String(),
            ],
        ],
    ]);

    $orderId = $response->json('data.createInternalOrder.id');
    $order = Order::find($orderId);
    expect($order->updates)->toHaveCount(1)
        ->and($order->updates->first()->to_status)->toBe(OrderStatus::Confirmed)
        ->and($order->updates->first()->updated_by)->toBe($designer->id);
});

// --- Lifecycle of internal orders ---

it('allows designer to advance internal order through production stages', function () {
    $designer = createDesignerUser();
    $order = Order::factory()->create([
        'client_id' => null,
        'designer_id' => $designer->id,
        'is_internal' => true,
        'status' => 'confirmed',
        'confirmed_price' => 40000,
    ]);

    // Deposit must be paid before production (designer pays on internal orders)
    \App\Models\Payment::factory()->deposit()->success()->create([
        'order_id' => $order->id,
        'payer_id' => $designer->id,
        'amount' => 20000,
    ]);

    $stages = ['fabric_ready', 'cutting', 'sewing', 'finishing', 'ready'];

    foreach ($stages as $stage) {
        $response = $this->actingAs($designer, 'sanctum')->postJson('/graphql', [
            'query' => '
                mutation ($input: UpdateOrderStatusInput!) {
                    updateOrderStatus(input: $input) { id status }
                }
            ',
            'variables' => [
                'input' => ['orderId' => $order->id, 'status' => $stage],
            ],
        ]);
        $response->assertOk();
        expect($response->json('data.updateOrderStatus.status'))->toBe($stage);
    }
});

it('allows designer to cancel an internal order', function () {
    $designer = createDesignerUser();
    $order = Order::factory()->create([
        'client_id' => null,
        'designer_id' => $designer->id,
        'is_internal' => true,
        'status' => 'confirmed',
        'confirmed_price' => 30000,
    ]);

    $response = $this->actingAs($designer, 'sanctum')->postJson('/graphql', [
        'query' => '
            mutation ($orderId: ID!, $reason: String) {
                cancelOrder(orderId: $orderId, reason: $reason) { id status cancelReason }
            }
        ',
        'variables' => [
            'orderId' => $order->id,
            'reason' => 'Client changed their mind',
        ],
    ]);

    $response->assertOk();
    expect($response->json('data.cancelOrder.status'))->toBe('cancelled')
        ->and($response->json('data.cancelOrder.cancelReason'))->toBe('Client changed their mind');
});

it('allows designer to confirm delivery on internal order without client', function () {
    $designer = createDesignerUser();
    $order = Order::factory()->create([
        'client_id' => null,
        'designer_id' => $designer->id,
        'is_internal' => true,
        'status' => 'ready',
        'confirmed_price' => 45000,
    ]);

    $response = $this->actingAs($designer, 'sanctum')->postJson('/graphql', [
        'query' => '
            mutation ($orderId: ID!) {
                confirmDelivery(orderId: $orderId) { id status deliveredAt }
            }
        ',
        'variables' => ['orderId' => $order->id],
    ]);

    $response->assertOk();
    expect($response->json('data.confirmDelivery.status'))->toBe('delivered')
        ->and($response->json('data.confirmDelivery.deliveredAt'))->not->toBeNull();
});

// --- Phone linking on signup ---

it('links internal orders when client signs up with matching phone', function () {
    $designer = createDesignerUser();

    // Create two internal orders with the same phone
    $order1 = Order::factory()->create([
        'client_id' => null,
        'designer_id' => $designer->id,
        'is_internal' => true,
        'client_phone' => '+233501234567',
        'client_name' => 'Yaa Asantewaa',
        'status' => 'confirmed',
        'confirmed_price' => 20000,
    ]);
    $order2 = Order::factory()->create([
        'client_id' => null,
        'designer_id' => $designer->id,
        'is_internal' => true,
        'client_phone' => '+233501234567',
        'client_name' => 'Yaa Asantewaa',
        'status' => 'sewing',
        'confirmed_price' => 35000,
    ]);

    // Simulate signup with matching phone
    $authService = app(AuthService::class);
    $result = $authService->findOrCreateByPhone('+233501234567');
    $newUser = $result['user'];

    // Both orders should now be linked
    $order1->refresh();
    $order2->refresh();
    expect($order1->client_id)->toBe($newUser->id)
        ->and($order2->client_id)->toBe($newUser->id);
});

// --- Query access ---

it('shows internal orders in designer myOrders query', function () {
    $designer = createDesignerUser();
    Order::factory()->create([
        'client_id' => null,
        'designer_id' => $designer->id,
        'is_internal' => true,
        'status' => 'confirmed',
        'confirmed_price' => 40000,
    ]);

    $response = $this->actingAs($designer, 'sanctum')->postJson('/graphql', [
        'query' => '
            query { myOrders { data { id isInternal } paginatorInfo { count } } }
        ',
    ]);

    $response->assertOk();
    $data = $response->json('data.myOrders.data');
    expect($data)->toHaveCount(1)
        ->and($data[0]['isInternal'])->toBeTrue();
});

it('allows designer to view internal order detail', function () {
    $designer = createDesignerUser();
    $order = Order::factory()->create([
        'client_id' => null,
        'designer_id' => $designer->id,
        'is_internal' => true,
        'status' => 'confirmed',
        'confirmed_price' => 40000,
        'client_name' => 'Test Walk-in',
    ]);

    $response = $this->actingAs($designer, 'sanctum')->postJson('/graphql', [
        'query' => '
            query ($id: ID!) {
                order(id: $id) { id isInternal clientName clientDisplayName hasLinkedClient }
            }
        ',
        'variables' => ['id' => $order->id],
    ]);

    $response->assertOk();
    $data = $response->json('data.order');
    expect($data['isInternal'])->toBeTrue()
        ->and($data['clientName'])->toBe('Test Walk-in')
        ->and($data['clientDisplayName'])->toBe('Test Walk-in')
        ->and($data['hasLinkedClient'])->toBeFalse();
});

it('requires authentication for creating internal orders', function () use ($internalOrderMutation) {
    $response = $this->postJson('/graphql', [
        'query' => $internalOrderMutation,
        'variables' => [
            'input' => [
                'garmentType' => 'dress',
                'budgetMin' => 18000,
                'budgetMax' => 20000,
                'deadline' => now()->addDays(7)->toIso8601String(),
            ],
        ],
    ]);

    $response->assertOk();
    expect($response->json('errors'))->not->toBeNull();
});

// --- Idempotency: clientRequestId dedup ---

it('returns the same order when the same clientRequestId is replayed by the same designer', function () use ($internalOrderMutation) {
    // Why this matters: the frontend retryLink re-fires mutations on 419
    // CSRF failures, and mobile users can double-tap submit before React
    // disables the button. Without dedup the backend used to silently
    // create duplicate orders - exactly the "happened a couple of times
    // for other clients" the designer reported.
    $designer = createDesignerUser();
    $requestId = '11111111-2222-3333-4444-555555555555';

    $payload = [
        'query' => $internalOrderMutation,
        'variables' => [
            'input' => [
                'garmentType' => 'kaba_and_slit',
                'budgetMin' => 30000,
                'budgetMax' => 35000,
                'deadline' => now()->addDays(14)->toIso8601String(),
                'clientRequestId' => $requestId,
            ],
        ],
    ];

    $first = $this->actingAs($designer, 'sanctum')->postJson('/graphql', $payload);
    $second = $this->actingAs($designer, 'sanctum')->postJson('/graphql', $payload);

    $first->assertOk()->assertJsonMissingPath('errors');
    $second->assertOk()->assertJsonMissingPath('errors');

    $firstId = $first->json('data.createInternalOrder.id');
    $secondId = $second->json('data.createInternalOrder.id');

    expect($firstId)->toBe($secondId);
    expect(Order::query()->where('designer_id', $designer->id)->count())->toBe(1);
});

it('lets a different designer reuse the same clientRequestId without colliding', function () use ($internalOrderMutation) {
    // The unique index is scoped to (designer_id, client_request_id) so two
    // independent designers can each mint their own UUIDs (or coincidentally
    // the same one) without affecting each other.
    $designerA = createDesignerUser();
    $designerB = createDesignerUser();
    $requestId = 'aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee';

    $payload = [
        'query' => $internalOrderMutation,
        'variables' => [
            'input' => [
                'garmentType' => 'suit',
                'budgetMin' => 40000,
                'budgetMax' => 50000,
                'deadline' => now()->addDays(10)->toIso8601String(),
                'clientRequestId' => $requestId,
            ],
        ],
    ];

    $a = $this->actingAs($designerA, 'sanctum')->postJson('/graphql', $payload);
    $b = $this->actingAs($designerB, 'sanctum')->postJson('/graphql', $payload);

    $a->assertOk()->assertJsonMissingPath('errors');
    $b->assertOk()->assertJsonMissingPath('errors');

    expect($a->json('data.createInternalOrder.id'))
        ->not->toBe($b->json('data.createInternalOrder.id'));
    expect(Order::query()->count())->toBe(2);
});

it('still creates an order when no clientRequestId is supplied (back-compat)', function () use ($internalOrderMutation) {
    $designer = createDesignerUser();

    $response = $this->actingAs($designer, 'sanctum')->postJson('/graphql', [
        'query' => $internalOrderMutation,
        'variables' => [
            'input' => [
                'garmentType' => 'dress',
                'budgetMin' => 15000,
                'budgetMax' => 18000,
                'deadline' => now()->addDays(7)->toIso8601String(),
            ],
        ],
    ]);

    $response->assertOk()->assertJsonMissingPath('errors');
    expect($response->json('data.createInternalOrder.id'))->not->toBeNull();
});

// --- External client by email (the email-only walk-in path) ---

it('links the order to an existing user when clientEmail matches', function () use ($internalOrderMutation) {
    // Social-login user with no phone on record. Designer types their
    // email - the order should get client_id set so the user gets the
    // in-app + push notifications, not just a parked email.
    $designer = createDesignerUser();
    $existing = User::factory()->create([
        'email' => 'ama.owusu@example.com',
        'phone' => null,
    ]);

    $response = $this->actingAs($designer, 'sanctum')->postJson('/graphql', [
        'query' => $internalOrderMutation,
        'variables' => [
            'input' => [
                'garmentType' => 'suit',
                'clientEmail' => 'ama.owusu@example.com',
                'budgetMin' => 25000,
                'budgetMax' => 30000,
                'deadline' => now()->addDays(14)->toIso8601String(),
            ],
        ],
    ]);

    $response->assertOk()->assertJsonMissingPath('errors');
    $data = $response->json('data.createInternalOrder');
    expect($data['clientId'])->toBe($existing->id)
        ->and($data['hasLinkedClient'])->toBeTrue();
});

it('matches clientEmail case-insensitively when linking to an existing user', function () use ($internalOrderMutation) {
    // Postgres is case-sensitive on `=`. The resolver lowercases the
    // input + uses LOWER(email) so a stored "ama.owusu@example.com" still
    // matches a designer entering "Ama.Owusu@Example.com".
    $designer = createDesignerUser();
    $existing = User::factory()->create([
        'email' => 'ama.owusu@example.com',
    ]);

    $response = $this->actingAs($designer, 'sanctum')->postJson('/graphql', [
        'query' => $internalOrderMutation,
        'variables' => [
            'input' => [
                'garmentType' => 'dress',
                'clientEmail' => 'Ama.Owusu@Example.com',
                'budgetMin' => 18000,
                'budgetMax' => 22000,
                'deadline' => now()->addDays(10)->toIso8601String(),
            ],
        ],
    ]);

    $response->assertOk()->assertJsonMissingPath('errors');
    expect($response->json('data.createInternalOrder.clientId'))->toBe($existing->id);
});

it('parks the email on the order when no user matches (walk-in path)', function () {
    // Email-only walk-in: no existing user, so client_id stays null but
    // client_email is stored so a later signup with that email claims
    // the order via AuthService::linkOrdersByEmail.
    $designer = createDesignerUser();

    $response = $this->actingAs($designer, 'sanctum')->postJson('/graphql', [
        'query' => '
            mutation ($input: CreateInternalOrderInput!) {
                createInternalOrder(input: $input) {
                    id
                    clientId
                    hasLinkedClient
                }
            }
        ',
        'variables' => [
            'input' => [
                'garmentType' => 'agbada',
                'clientEmail' => 'orphan@example.com',
                'clientName' => 'Email Walk-In',
                'budgetMin' => 12000,
                'budgetMax' => 15000,
                'deadline' => now()->addDays(7)->toIso8601String(),
            ],
        ],
    ]);

    $response->assertOk()->assertJsonMissingPath('errors');
    expect($response->json('data.createInternalOrder.clientId'))->toBeNull();

    $orderId = $response->json('data.createInternalOrder.id');
    expect(Order::find($orderId)->client_email)->toBe('orphan@example.com');
});

it('rejects an invalid email format with a friendly message', function () use ($internalOrderMutation) {
    $designer = createDesignerUser();

    $response = $this->actingAs($designer, 'sanctum')->postJson('/graphql', [
        'query' => $internalOrderMutation,
        'variables' => [
            'input' => [
                'garmentType' => 'dress',
                'clientEmail' => 'not-an-email',
                'budgetMin' => 10000,
                'budgetMax' => 12000,
                'deadline' => now()->addDays(7)->toIso8601String(),
            ],
        ],
    ]);

    $response->assertOk();
    expect($response->json('errors'))->not->toBeEmpty();
    expect($response->json('errors.0.message'))->toContain('valid email');
});

it('accepts both clientPhone and clientEmail together on a walk-in order', function () use ($internalOrderMutation) {
    $designer = createDesignerUser();

    $response = $this->actingAs($designer, 'sanctum')->postJson('/graphql', [
        'query' => $internalOrderMutation,
        'variables' => [
            'input' => [
                'garmentType' => 'suit',
                'clientPhone' => '+233244111222',
                'clientEmail' => 'dual@example.com',
                'clientName' => 'Dual Handle',
                'budgetMin' => 20000,
                'budgetMax' => 25000,
                'deadline' => now()->addDays(7)->toIso8601String(),
            ],
        ],
    ]);

    $response->assertOk()->assertJsonMissingPath('errors');
    $orderId = $response->json('data.createInternalOrder.id');
    $order = Order::find($orderId);
    expect($order->client_phone)->toBe('+233244111222');
    expect($order->client_email)->toBe('dual@example.com');
});
