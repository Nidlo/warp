<?php

declare(strict_types=1);

use App\Enums\OrderStatus;
use App\Models\DesignerProfile;
use App\Models\Measurement;
use App\Models\Order;
use App\Models\OrderUpdate;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function makeDesigner(): User
{
    $user = User::factory()->designer()->create();
    DesignerProfile::factory()->create(['user_id' => $user->id, 'is_accepting_orders' => true]);

    return $user;
}

$updateOrderMutation = '
    mutation ($input: UpdateOrderInput!) {
        updateOrder(input: $input) {
            id
            status
            notes
            budgetMin
            budgetMax
            confirmedPrice
            deadline
            deadlineStart
            blueprint
            measurementId
            clientId
            clientName
            clientPhone
        }
    }
';

// --- Designer Edits ---

it('allows designer to edit notes on internal order', function () use ($updateOrderMutation) {
    $designer = makeDesigner();
    $order = Order::factory()->create([
        'client_id' => null,
        'designer_id' => $designer->id,
        'is_internal' => true,
        'status' => 'confirmed',
        'confirmed_price' => 40000,
    ]);

    $response = $this->actingAs($designer, 'sanctum')->postJson('/graphql', [
        'query' => $updateOrderMutation,
        'variables' => [
            'input' => [
                'orderId' => $order->id,
                'notes' => 'Updated notes for the order',
            ],
        ],
    ]);

    $response->assertOk();
    $data = $response->json('data.updateOrder');
    expect($data['notes'])->toBe('Updated notes for the order');
});

it('allows designer to edit garment type in blueprint', function () use ($updateOrderMutation) {
    $designer = makeDesigner();
    $order = Order::factory()->create([
        'designer_id' => $designer->id,
        'is_internal' => true,
        'client_id' => null,
        'status' => 'confirmed',
        'confirmed_price' => 30000,
        'blueprint' => ['garment_type' => 'dress'],
    ]);

    $response = $this->actingAs($designer, 'sanctum')->postJson('/graphql', [
        'query' => $updateOrderMutation,
        'variables' => [
            'input' => [
                'orderId' => $order->id,
                'garmentType' => 'kaba_and_slit',
            ],
        ],
    ]);

    $response->assertOk();
    $data = $response->json('data.updateOrder');
    expect($data['blueprint']['garment_type'])->toBe('kaba_and_slit');
});

it('allows designer to update budget range on a still-pending order', function () use ($updateOrderMutation) {
    $designer = makeDesigner();
    // Pending + no confirmed_price = pricing still negotiable.
    $order = Order::factory()->create([
        'designer_id' => $designer->id,
        'is_internal' => true,
        'client_id' => null,
        'status' => 'pending',
        'confirmed_price' => null,
        'budget_min' => 40000,
        'budget_max' => 50000,
    ]);

    $response = $this->actingAs($designer, 'sanctum')->postJson('/graphql', [
        'query' => $updateOrderMutation,
        'variables' => [
            'input' => [
                'orderId' => $order->id,
                'budgetMin' => 45000,
                'budgetMax' => 60000,
            ],
        ],
    ]);

    $response->assertOk();
    $data = $response->json('data.updateOrder');
    expect($data['budgetMin'])->toBe(45000)
        ->and($data['budgetMax'])->toBe(60000);
});

it('allows designer to update deadline', function () use ($updateOrderMutation) {
    $designer = makeDesigner();
    $order = Order::factory()->create([
        'designer_id' => $designer->id,
        'is_internal' => true,
        'client_id' => null,
        'status' => 'confirmed',
        'confirmed_price' => 30000,
        'deadline' => now()->addDays(14),
    ]);

    $newDeadline = now()->addDays(21)->toIso8601String();

    $response = $this->actingAs($designer, 'sanctum')->postJson('/graphql', [
        'query' => $updateOrderMutation,
        'variables' => [
            'input' => [
                'orderId' => $order->id,
                'deadline' => $newDeadline,
            ],
        ],
    ]);

    $response->assertOk();
    expect($response->json('data.updateOrder.deadline'))->not->toBeNull();
});

it('allows designer to update fabric types and additional details', function () use ($updateOrderMutation) {
    $designer = makeDesigner();
    $order = Order::factory()->create([
        'designer_id' => $designer->id,
        'is_internal' => true,
        'client_id' => null,
        'status' => 'confirmed',
        'confirmed_price' => 35000,
        'blueprint' => ['garment_type' => 'suit'],
    ]);

    $response = $this->actingAs($designer, 'sanctum')->postJson('/graphql', [
        'query' => $updateOrderMutation,
        'variables' => [
            'input' => [
                'orderId' => $order->id,
                'fabricTypes' => ['cotton', 'silk'],
                'additionalDetails' => ['beading', 'embroidery'],
            ],
        ],
    ]);

    $response->assertOk();
    $data = $response->json('data.updateOrder');
    expect($data['blueprint']['fabric_types'])->toBe(['cotton', 'silk'])
        ->and($data['blueprint']['additional_details'])->toBe(['beading', 'embroidery']);
});

it('allows designer to add reference images', function () use ($updateOrderMutation) {
    $designer = makeDesigner();
    $order = Order::factory()->create([
        'designer_id' => $designer->id,
        'is_internal' => true,
        'client_id' => null,
        'status' => 'confirmed',
        'confirmed_price' => 25000,
    ]);

    $response = $this->actingAs($designer, 'sanctum')->postJson('/graphql', [
        'query' => $updateOrderMutation,
        'variables' => [
            'input' => [
                'orderId' => $order->id,
                'referenceImages' => ['https://ik.imagekit.io/snad/img1.jpg', 'https://ik.imagekit.io/snad/img2.jpg'],
            ],
        ],
    ]);

    $response->assertOk();
    $data = $response->json('data.updateOrder');
    expect($data['blueprint']['reference_images'])->toHaveCount(2);
});

it('allows designer to link one of their existing clients by ID', function () use ($updateOrderMutation) {
    $designer = makeDesigner();
    $client = User::factory()->client()->create();
    Order::factory()->create(['designer_id' => $designer->id, 'client_id' => $client->id]);
    $order = Order::factory()->create([
        'designer_id' => $designer->id,
        'is_internal' => true,
        'client_id' => null,
        'status' => 'confirmed',
        'confirmed_price' => 30000,
    ]);

    $response = $this->actingAs($designer, 'sanctum')->postJson('/graphql', [
        'query' => $updateOrderMutation,
        'variables' => [
            'input' => [
                'orderId' => $order->id,
                'clientId' => $client->id,
            ],
        ],
    ]);

    $response->assertOk();
    expect($response->json('data.updateOrder.clientId'))->toBe($client->id);
});

it('refuses to link an account the designer has no order with', function () use ($updateOrderMutation) {
    $designer = makeDesigner();
    $stranger = User::factory()->client()->create();
    $order = Order::factory()->create([
        'designer_id' => $designer->id,
        'is_internal' => true,
        'client_id' => null,
        'status' => 'confirmed',
        'confirmed_price' => 30000,
    ]);

    $response = $this->actingAs($designer, 'sanctum')->postJson('/graphql', [
        'query' => $updateOrderMutation,
        'variables' => ['input' => ['orderId' => $order->id, 'clientId' => $stranger->id]],
    ]);

    expect($response->json('errors.0.extensions.validation.clientId'))->not->toBeNull();
    expect($order->fresh()->client_id)->toBeNull();
});

it('auto-links client when phone matches existing user on update', function () use ($updateOrderMutation) {
    $designer = makeDesigner();
    $client = User::factory()->client()->create(['phone' => '+233241234567']);
    $order = Order::factory()->create([
        'designer_id' => $designer->id,
        'is_internal' => true,
        'client_id' => null,
        'status' => 'confirmed',
        'confirmed_price' => 30000,
    ]);

    $response = $this->actingAs($designer, 'sanctum')->postJson('/graphql', [
        'query' => $updateOrderMutation,
        'variables' => [
            'input' => [
                'orderId' => $order->id,
                'clientPhone' => '+233241234567',
            ],
        ],
    ]);

    $response->assertOk();
    expect($response->json('data.updateOrder.clientId'))->toBe($client->id)
        ->and($response->json('data.updateOrder.clientPhone'))->toBe('+233241234567');
});

it('normalises client_phone on update so local-format input still auto-links (BE-ORDER-08)', function () use ($updateOrderMutation) {
    // The client signed up self-service and has the canonical international
    // form on `users.phone`. The designer typing the bookkeeping entry uses
    // the everyday local form (`0241234567`). Without normalize-on-write,
    // these two never join up. (BE-M13)
    \App\Models\Country::firstOrCreate(['iso2' => 'GH'], [
        'name' => 'Ghana',
        'iso3' => 'GHA',
        'phone_code' => '233',
        'is_active' => true,
        'phone_digits' => 10,
        'phone_starts_with_zero' => true,
    ]);
    \Illuminate\Support\Facades\Cache::forget('active_countries');

    $designer = makeDesigner();
    $client = User::factory()->client()->create(['phone' => '+233241234567']);
    $order = Order::factory()->create([
        'designer_id' => $designer->id,
        'is_internal' => true,
        'client_id' => null,
        'status' => 'confirmed',
        'confirmed_price' => 30000,
    ]);

    $response = $this->actingAs($designer, 'sanctum')->postJson('/graphql', [
        'query' => $updateOrderMutation,
        'variables' => [
            'input' => [
                'orderId' => $order->id,
                'clientPhone' => '0241234567', // local form
            ],
        ],
    ]);

    $response->assertOk();
    $response->assertJsonMissingPath('errors');
    expect($response->json('data.updateOrder.clientId'))->toBe($client->id);
    // Stored value is the normalized international form, not the raw input.
    expect($response->json('data.updateOrder.clientPhone'))->toBe('+233241234567');
});

it('allows designer to attach a measurement the client shared by ordering from them', function () use ($updateOrderMutation) {
    $designer = makeDesigner();
    $client = User::factory()->client()->create();
    Order::factory()->create([
        'designer_id' => $designer->id,
        'client_id' => $client->id,
        'is_internal' => false,
    ]);
    $measurement = Measurement::factory()->create(['user_id' => $client->id]);
    $order = Order::factory()->create([
        'designer_id' => $designer->id,
        'client_id' => $client->id,
        'is_internal' => true,
        'status' => 'confirmed',
        'confirmed_price' => 30000,
    ]);

    $response = $this->actingAs($designer, 'sanctum')->postJson('/graphql', [
        'query' => $updateOrderMutation,
        'variables' => [
            'input' => [
                'orderId' => $order->id,
                'measurementId' => $measurement->id,
            ],
        ],
    ]);

    $response->assertOk();
    expect($response->json('data.updateOrder.measurementId'))->toBe($measurement->id);
});

// --- Audit Trail ---

it('creates audit trail on every edit', function () use ($updateOrderMutation) {
    $designer = makeDesigner();
    // Pending + no confirmed_price so the budget edit is allowed under
    // the H-4 pricing-lock rule.
    $order = Order::factory()->create([
        'designer_id' => $designer->id,
        'is_internal' => true,
        'client_id' => null,
        'status' => 'pending',
        'confirmed_price' => null,
        'budget_min' => 25000,
        'budget_max' => 30000,
    ]);

    $this->actingAs($designer, 'sanctum')->postJson('/graphql', [
        'query' => $updateOrderMutation,
        'variables' => [
            'input' => [
                'orderId' => $order->id,
                'budgetMin' => 28000,
                'budgetMax' => 35000,
                'notes' => 'Client negotiated a higher budget',
            ],
        ],
    ]);

    $updates = OrderUpdate::where('order_id', $order->id)->get();
    expect($updates)->toHaveCount(1);

    $update = $updates->first();
    expect($update->from_status)->toBe(OrderStatus::Pending)
        ->and($update->to_status)->toBe(OrderStatus::Pending)
        ->and($update->notes)->toContain('Budget updated')
        ->and($update->notes)->toContain('Notes updated')
        ->and($update->updated_by)->toBe($designer->id);
});

// --- Restrictions ---

it('cannot edit delivered order', function () use ($updateOrderMutation) {
    $designer = makeDesigner();
    $order = Order::factory()->create([
        'designer_id' => $designer->id,
        'is_internal' => true,
        'client_id' => null,
        'status' => 'delivered',
        'confirmed_price' => 30000,
    ]);

    $response = $this->actingAs($designer, 'sanctum')->postJson('/graphql', [
        'query' => $updateOrderMutation,
        'variables' => [
            'input' => [
                'orderId' => $order->id,
                'notes' => 'Trying to edit delivered order',
            ],
        ],
    ]);

    $response->assertOk();
    expect($response->json('errors'))->not->toBeNull()
        ->and($response->json('data.updateOrder'))->toBeNull();
});

it('cannot edit cancelled order', function () use ($updateOrderMutation) {
    $designer = makeDesigner();
    $order = Order::factory()->create([
        'designer_id' => $designer->id,
        'is_internal' => true,
        'client_id' => null,
        'status' => 'cancelled',
        'confirmed_price' => 30000,
    ]);

    $response = $this->actingAs($designer, 'sanctum')->postJson('/graphql', [
        'query' => $updateOrderMutation,
        'variables' => [
            'input' => [
                'orderId' => $order->id,
                'notes' => 'Trying to edit cancelled order',
            ],
        ],
    ]);

    $response->assertOk();
    expect($response->json('errors'))->not->toBeNull()
        ->and($response->json('data.updateOrder'))->toBeNull();
});

it('prevents non-participant from editing order', function () use ($updateOrderMutation) {
    $designer = makeDesigner();
    $otherDesigner = makeDesigner();
    $order = Order::factory()->create([
        'designer_id' => $designer->id,
        'is_internal' => true,
        'client_id' => null,
        'status' => 'confirmed',
        'confirmed_price' => 30000,
    ]);

    $response = $this->actingAs($otherDesigner, 'sanctum')->postJson('/graphql', [
        'query' => $updateOrderMutation,
        'variables' => [
            'input' => [
                'orderId' => $order->id,
                'notes' => 'Trying to edit someone else\'s order',
            ],
        ],
    ]);

    $response->assertOk();
    expect($response->json('errors'))->not->toBeNull()
        ->and($response->json('data.updateOrder'))->toBeNull();
});

it('allows client to edit only notes', function () use ($updateOrderMutation) {
    $designer = makeDesigner();
    $client = User::factory()->client()->create();
    $order = Order::factory()->create([
        'designer_id' => $designer->id,
        'client_id' => $client->id,
        'status' => 'confirmed',
        'confirmed_price' => 30000,
    ]);

    // Client edits notes: should succeed
    $response = $this->actingAs($client, 'sanctum')->postJson('/graphql', [
        'query' => $updateOrderMutation,
        'variables' => [
            'input' => [
                'orderId' => $order->id,
                'notes' => 'Client updated notes',
            ],
        ],
    ]);

    $response->assertOk();
    expect($response->json('data.updateOrder.notes'))->toBe('Client updated notes');

    // Client tries to edit budget: should fail
    $response = $this->actingAs($client, 'sanctum')->postJson('/graphql', [
        'query' => $updateOrderMutation,
        'variables' => [
            'input' => [
                'orderId' => $order->id,
                'budgetMin' => 50000,
            ],
        ],
    ]);

    $response->assertOk();
    expect($response->json('errors'))->not->toBeNull()
        ->and($response->json('data.updateOrder'))->toBeNull();
});

// BE-NIDLO-ORDER-09: exhaustive client-authorization gap from 99_FINDINGS.
// The "edit only notes" rule must hold across every mutation field a client
// could try to slip through, not just budgetMin.
dataset('clientForbiddenInputs', [
    'budgetMax' => [['budgetMax' => 80000]],
    'deadline' => [['deadline' => '2027-12-31']],
    'deadlineStart' => [['deadlineStart' => '2027-11-01']],
    'garmentType (blueprint)' => [['garmentType' => 'agbada']],
    'description (blueprint)' => [['description' => 'I changed my mind']],
    'fabricTypes (blueprint)' => [['fabricTypes' => ['silk']]],
    'additionalDetails (blueprint)' => [['additionalDetails' => ['lining']]],
    'referenceImages (blueprint)' => [['referenceImages' => ['https://ik.imagekit.io/snad/x.jpg']]],
    'measurementId' => [['measurementId' => '00000000-0000-0000-0000-000000000000']],
    'clientId' => [['clientId' => '00000000-0000-0000-0000-000000000000']],
    'clientName' => [['clientName' => 'Hacked Name']],
    'clientPhone' => [['clientPhone' => '+233241234999']],
]);

it('rejects every non-notes field a client tries to send (BE-ORDER-09)', function (array $forbiddenFragment) use ($updateOrderMutation) {
    $designer = makeDesigner();
    $client = User::factory()->client()->create();
    $order = Order::factory()->create([
        'designer_id' => $designer->id,
        'client_id' => $client->id,
        'status' => 'confirmed',
        'confirmed_price' => 30000,
        'budget_min' => 20000,
        'budget_max' => 50000,
    ]);
    $beforeBudgetMin = $order->budget_min;
    $beforeBudgetMax = $order->budget_max;
    $beforeBlueprint = $order->blueprint;

    $response = $this->actingAs($client, 'sanctum')->postJson('/graphql', [
        'query' => $updateOrderMutation,
        'variables' => [
            'input' => array_merge(['orderId' => $order->id], $forbiddenFragment),
        ],
    ]);

    $response->assertOk();
    expect($response->json('errors'))->not->toBeEmpty();
    expect($response->json('data.updateOrder'))->toBeNull();

    // Most importantly: the order row was not mutated.
    $fresh = $order->fresh();
    expect($fresh->budget_min)->toBe($beforeBudgetMin);
    expect($fresh->budget_max)->toBe($beforeBudgetMax);
    expect($fresh->blueprint)->toEqual($beforeBlueprint);
})->with('clientForbiddenInputs');

// --- Designer is authoritative on price + budget (post-confirmation editable) ---

it('lets the designer widen budget edits even after an order is confirmed', function () use ($updateOrderMutation) {
    $designer = makeDesigner();
    $order = Order::factory()->create([
        'designer_id' => $designer->id,
        'is_internal' => true,
        'client_id' => null,
        'status' => 'confirmed',
        'confirmed_price' => 50000,
        'budget_min' => 40000,
        'budget_max' => 60000,
    ]);

    $response = $this->actingAs($designer, 'sanctum')->postJson('/graphql', [
        'query' => $updateOrderMutation,
        'variables' => [
            'input' => [
                'orderId' => $order->id,
                'budgetMax' => 90000,
            ],
        ],
    ]);

    $response->assertOk()->assertJsonMissingPath('errors');
    expect($order->fresh()->budget_max)->toBe(90000);
});

it('still allows non-pricing edits on confirmed orders', function () use ($updateOrderMutation) {
    $designer = makeDesigner();
    $order = Order::factory()->create([
        'designer_id' => $designer->id,
        'is_internal' => true,
        'client_id' => null,
        'status' => 'confirmed',
        'confirmed_price' => 50000,
        'notes' => 'before',
    ]);

    $response = $this->actingAs($designer, 'sanctum')->postJson('/graphql', [
        'query' => $updateOrderMutation,
        'variables' => [
            'input' => [
                'orderId' => $order->id,
                'notes' => 'after',
            ],
        ],
    ]);

    $response->assertOk();
    $data = $response->json('data.updateOrder');
    expect($data['notes'])->toBe('after');
});
