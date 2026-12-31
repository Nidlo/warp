<?php

declare(strict_types=1);

use App\Models\DesignerProfile;
use App\Models\Order;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function createPendingOrder(?User $client = null, ?User $designer = null): Order
{
    $client ??= User::factory()->client()->create();
    $designer ??= User::factory()->designer()->create();
    DesignerProfile::factory()->create(['user_id' => $designer->id, 'is_accepting_orders' => true]);

    return Order::factory()->create([
        'client_id' => $client->id,
        'designer_id' => $designer->id,
        'budget_min' => 15000,
        'budget_max' => 50000,
    ]);
}

// --- respondToOrder ---

it('allows designer to accept a pending order at an explicit price', function () {
    $designer = User::factory()->designer()->create();
    $order = createPendingOrder(designer: $designer); // budget 15000-50000

    $response = $this->actingAs($designer, 'sanctum')->postJson('/graphql', [
        'query' => '
            mutation ($input: RespondToOrderInput!) {
                respondToOrder(input: $input) { id status confirmedPrice }
            }
        ',
        'variables' => [
            // 32000 sits inside the range to show the budget envelope
            // is a starting point, not auto-grabbed at budget_max.
            'input' => ['orderId' => $order->id, 'action' => 'accept', 'acceptedPrice' => 32000],
        ],
    ]);

    $response->assertOk()->assertJsonMissingPath('errors');
    $data = $response->json('data.respondToOrder');
    expect($data['status'])->toBe('confirmed');
    expect($data['confirmedPrice'])->toBe(32000);
});

it('rejects designer accept without an explicit price', function () {
    $designer = User::factory()->designer()->create();
    $order = createPendingOrder(designer: $designer);

    $response = $this->actingAs($designer, 'sanctum')->postJson('/graphql', [
        'query' => '
            mutation ($input: RespondToOrderInput!) {
                respondToOrder(input: $input) { id status confirmedPrice }
            }
        ',
        'variables' => [
            'input' => ['orderId' => $order->id, 'action' => 'accept'],
        ],
    ]);

    $response->assertOk();
    expect($response->json('errors'))->not->toBeNull();
    $order->refresh();
    expect($order->confirmed_price)->toBeNull()
        ->and($order->status->value)->toBe('pending');
});

it('allows designer to counter a pending order', function () {
    $designer = User::factory()->designer()->create();
    $order = createPendingOrder(designer: $designer);

    $response = $this->actingAs($designer, 'sanctum')->postJson('/graphql', [
        'query' => '
            mutation ($input: RespondToOrderInput!) {
                respondToOrder(input: $input) { id status counterPrice counterMessage }
            }
        ',
        'variables' => [
            'input' => [
                'orderId' => $order->id,
                'action' => 'counter',
                'counterPrice' => 65000,
                'counterMessage' => 'Premium fabric costs more.',
            ],
        ],
    ]);

    $response->assertOk()->assertJsonMissingPath('errors');
    $data = $response->json('data.respondToOrder');
    expect($data['status'])->toBe('pending');
    expect($data['counterPrice'])->toBe(65000);
    expect($data['counterMessage'])->toBe('Premium fabric costs more.');
});

it('allows client to confirm a counter offer', function () {
    $client = User::factory()->client()->create();
    $designer = User::factory()->designer()->create();
    $order = createPendingOrder(client: $client, designer: $designer);
    $order->offers()->create(['amount' => 65000, 'message' => 'Premium fabric.', 'state' => 'open']);

    $response = $this->actingAs($client, 'sanctum')->postJson('/graphql', [
        'query' => '
            mutation ($orderId: ID!) {
                confirmOrder(orderId: $orderId) { id status confirmedPrice }
            }
        ',
        'variables' => ['orderId' => $order->id],
    ]);

    $response->assertOk()->assertJsonMissingPath('errors');
    $data = $response->json('data.confirmOrder');
    expect($data['status'])->toBe('confirmed');
    expect($data['confirmedPrice'])->toBe(65000);
});

it('allows designer to decline a pending order', function () {
    $designer = User::factory()->designer()->create();
    $order = createPendingOrder(designer: $designer);

    $response = $this->actingAs($designer, 'sanctum')->postJson('/graphql', [
        'query' => '
            mutation ($input: RespondToOrderInput!) {
                respondToOrder(input: $input) { id status declineReason }
            }
        ',
        'variables' => [
            'input' => [
                'orderId' => $order->id,
                'action' => 'decline',
                'declineReason' => 'Too busy this month.',
            ],
        ],
    ]);

    $response->assertOk()->assertJsonMissingPath('errors');
    $data = $response->json('data.respondToOrder');
    expect($data['status'])->toBe('declined');
    expect($data['declineReason'])->toBe('Too busy this month.');
});

// --- updateOrderStatus (production stages) ---

it('allows designer to advance through production stages sequentially', function () {
    $designer = User::factory()->designer()->create();
    $client = User::factory()->client()->create();
    $order = createPendingOrder(client: $client, designer: $designer);
    $order->update(['status' => 'confirmed', 'confirmed_price' => 50000]);

    // Deposit must be paid before production can start
    \App\Models\Payment::factory()->deposit()->success()->create([
        'order_id' => $order->id,
        'payer_id' => $client->id,
        'amount' => 25000,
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
                'input' => ['orderId' => $order->id, 'status' => $stage, 'notes' => "Moving to {$stage}."],
            ],
        ]);

        $response->assertOk()->assertJsonMissingPath('errors');
        expect($response->json('data.updateOrderStatus.status'))->toBe($stage);
    }

    // ready_at stamped when the designer reached Ready, so stats can
    // measure designer punctuality independent of client confirmation.
    expect($order->refresh()->ready_at)->not->toBeNull();
});

it('persists up to 5 progress photos on a status transition and surfaces them on the timeline', function () {
    $designer = User::factory()->designer()->create();
    $client = User::factory()->client()->create();
    $order = createPendingOrder(client: $client, designer: $designer);
    $order->update(['status' => 'confirmed', 'confirmed_price' => 50000]);
    \App\Models\Payment::factory()->deposit()->success()->create([
        'order_id' => $order->id,
        'payer_id' => $client->id,
        'amount' => 25000,
    ]);

    $mock = Mockery::mock(\App\Services\Media\ImageKitService::class);
    $mock->shouldReceive('upload')->times(3)->andReturnUsing(function () {
        static $i = 0;
        $i++;

        return [
            'url' => "https://ik.imagekit.io/snad/nidlo/testing/progress/p{$i}.jpg",
            'thumbnail_url' => "https://ik.imagekit.io/snad/tr:w-300/nidlo/testing/progress/p{$i}.jpg",
            'public_id' => "progress_p{$i}",
            'tags' => [],
        ];
    });
    app()->instance(\App\Services\Media\ImageKitService::class, $mock);

    $files = [
        \Illuminate\Http\UploadedFile::fake()->image('p1.jpg'),
        \Illuminate\Http\UploadedFile::fake()->image('p2.jpg'),
        \Illuminate\Http\UploadedFile::fake()->image('p3.jpg'),
    ];

    $response = test()->actingAs($designer, 'sanctum')->call(
        'POST',
        '/graphql',
        [
            'operations' => json_encode([
                'query' => 'mutation ($input: UpdateOrderStatusInput!) { updateOrderStatus(input: $input) { id status } }',
                'variables' => ['input' => [
                    'orderId' => $order->id,
                    'status' => 'fabric_ready',
                    'photos' => [null, null, null],
                ]],
            ]),
            'map' => json_encode([
                '0' => ['variables.input.photos.0'],
                '1' => ['variables.input.photos.1'],
                '2' => ['variables.input.photos.2'],
            ]),
        ],
        [],
        ['0' => $files[0], '1' => $files[1], '2' => $files[2]],
        ['CONTENT_TYPE' => 'multipart/form-data'],
    );

    $response->assertOk()->assertJsonMissingPath('errors');

    $latest = $order->fresh()->updates()->latest('id')->first();
    expect($latest->photos)->toBeArray()
        ->and(count($latest->photos))->toBe(3)
        ->and($latest->photos[0])->toStartWith('https://ik.imagekit.io/');

    $timeline = test()->actingAs($designer, 'sanctum')->postJson('/graphql', [
        'query' => '
            query ($id: ID!) {
                order(id: $id) { updates { id toStatus photos } }
            }
        ',
        'variables' => ['id' => $order->id],
    ]);
    $updates = collect($timeline->json('data.order.updates'))
        ->firstWhere('toStatus', 'fabric_ready');
    expect($updates['photos'])->toHaveCount(3);
});

it('rejects more than 5 progress photos on a status transition with a friendly message', function () {
    $designer = User::factory()->designer()->create();
    $client = User::factory()->client()->create();
    $order = createPendingOrder(client: $client, designer: $designer);
    $order->update(['status' => 'confirmed', 'confirmed_price' => 50000]);
    \App\Models\Payment::factory()->deposit()->success()->create([
        'order_id' => $order->id,
        'payer_id' => $client->id,
        'amount' => 25000,
    ]);

    $files = collect(range(1, 6))
        ->mapWithKeys(fn ($i) => [(string) ($i - 1) => \Illuminate\Http\UploadedFile::fake()->image("p{$i}.jpg")])
        ->all();
    $map = collect(range(0, 5))
        ->mapWithKeys(fn ($i) => [(string) $i => ['variables.input.photos.'.$i]])
        ->all();

    $response = test()->actingAs($designer, 'sanctum')->call(
        'POST',
        '/graphql',
        [
            'operations' => json_encode([
                'query' => 'mutation ($input: UpdateOrderStatusInput!) { updateOrderStatus(input: $input) { id status } }',
                'variables' => ['input' => [
                    'orderId' => $order->id,
                    'status' => 'fabric_ready',
                    'photos' => array_fill(0, 6, null),
                ]],
            ]),
            'map' => json_encode($map),
        ],
        [],
        $files,
        ['CONTENT_TYPE' => 'multipart/form-data'],
    );

    $response->assertOk();
    expect($response->json('errors.0.extensions.validation.photos.0'))
        ->toContain('up to 5 progress photos');
    expect($order->fresh()->status->value)->toBe('confirmed');
});

it('rejects skipping production stages', function () {
    $designer = User::factory()->designer()->create();
    $order = createPendingOrder(designer: $designer);
    $order->update(['status' => 'confirmed', 'confirmed_price' => 50000]);

    $response = $this->actingAs($designer, 'sanctum')->postJson('/graphql', [
        'query' => '
            mutation ($input: UpdateOrderStatusInput!) {
                updateOrderStatus(input: $input) { id status }
            }
        ',
        'variables' => [
            'input' => ['orderId' => $order->id, 'status' => 'sewing'],
        ],
    ]);

    $response->assertOk();
    expect($response->json('errors'))->not->toBeNull();
});

it('rejects backwards transitions', function () {
    $designer = User::factory()->designer()->create();
    $order = createPendingOrder(designer: $designer);
    $order->update(['status' => 'sewing', 'confirmed_price' => 50000]);

    $response = $this->actingAs($designer, 'sanctum')->postJson('/graphql', [
        'query' => '
            mutation ($input: UpdateOrderStatusInput!) {
                updateOrderStatus(input: $input) { id status }
            }
        ',
        'variables' => [
            'input' => ['orderId' => $order->id, 'status' => 'cutting'],
        ],
    ]);

    $response->assertOk();
    expect($response->json('errors'))->not->toBeNull();
});

// --- confirmDelivery ---

it('allows client to confirm delivery of a ready order', function () {
    $client = User::factory()->client()->create();
    $designer = User::factory()->designer()->create();
    $order = createPendingOrder(client: $client, designer: $designer);
    $order->update(['status' => 'ready', 'confirmed_price' => 50000]);

    $response = $this->actingAs($client, 'sanctum')->postJson('/graphql', [
        'query' => '
            mutation ($orderId: ID!) {
                confirmDelivery(orderId: $orderId) { id status deliveredAt }
            }
        ',
        'variables' => ['orderId' => $order->id],
    ]);

    $response->assertOk()->assertJsonMissingPath('errors');
    $data = $response->json('data.confirmDelivery');
    expect($data['status'])->toBe('delivered');
    expect($data['deliveredAt'])->not->toBeNull();
});

// --- cancelOrder ---

it('allows client to cancel a pending order', function () {
    $client = User::factory()->client()->create();
    $order = createPendingOrder(client: $client);

    $response = $this->actingAs($client, 'sanctum')->postJson('/graphql', [
        'query' => '
            mutation ($orderId: ID!, $reason: String) {
                cancelOrder(orderId: $orderId, reason: $reason) { id status cancelReason }
            }
        ',
        'variables' => ['orderId' => $order->id, 'reason' => 'Changed my mind.'],
    ]);

    $response->assertOk()->assertJsonMissingPath('errors');
    $data = $response->json('data.cancelOrder');
    expect($data['status'])->toBe('cancelled');
    expect($data['cancelReason'])->toBe('Changed my mind.');
});

it('allows designer to cancel during production', function () {
    $designer = User::factory()->designer()->create();
    $order = createPendingOrder(designer: $designer);
    $order->update(['status' => 'cutting', 'confirmed_price' => 50000]);

    $response = $this->actingAs($designer, 'sanctum')->postJson('/graphql', [
        'query' => '
            mutation ($orderId: ID!, $reason: String) {
                cancelOrder(orderId: $orderId, reason: $reason) { id status }
            }
        ',
        'variables' => ['orderId' => $order->id, 'reason' => 'Material unavailable.'],
    ]);

    $response->assertOk()->assertJsonMissingPath('errors');
    expect($response->json('data.cancelOrder.status'))->toBe('cancelled');
});

it('prevents client from cancelling after production starts', function () {
    $client = User::factory()->client()->create();
    $designer = User::factory()->designer()->create();
    $order = createPendingOrder(client: $client, designer: $designer);
    $order->update(['status' => 'cutting', 'confirmed_price' => 50000]);

    $response = $this->actingAs($client, 'sanctum')->postJson('/graphql', [
        'query' => '
            mutation ($orderId: ID!, $reason: String) {
                cancelOrder(orderId: $orderId, reason: $reason) { id status }
            }
        ',
        'variables' => ['orderId' => $order->id, 'reason' => 'Changed mind.'],
    ]);

    $response->assertOk();
    expect($response->json('errors'))->not->toBeNull();
});

// --- Authorization ---

it('prevents non-designer from responding to order', function () {
    $client = User::factory()->client()->create();
    $order = createPendingOrder(client: $client);

    $response = $this->actingAs($client, 'sanctum')->postJson('/graphql', [
        'query' => '
            mutation ($input: RespondToOrderInput!) {
                respondToOrder(input: $input) { id status }
            }
        ',
        'variables' => [
            'input' => ['orderId' => $order->id, 'action' => 'accept'],
        ],
    ]);

    $response->assertOk();
    expect($response->json('errors'))->not->toBeNull();
});

it('prevents non-participant from cancelling order', function () {
    $stranger = User::factory()->client()->create();
    $order = createPendingOrder();

    $response = $this->actingAs($stranger, 'sanctum')->postJson('/graphql', [
        'query' => '
            mutation ($orderId: ID!, $reason: String) {
                cancelOrder(orderId: $orderId, reason: $reason) { id status }
            }
        ',
        'variables' => ['orderId' => $order->id],
    ]);

    $response->assertOk();
    expect($response->json('errors'))->not->toBeNull();
});

it('creates order update records on each transition', function () {
    $designer = User::factory()->designer()->create();
    $client = User::factory()->client()->create();
    $order = createPendingOrder(client: $client, designer: $designer);

    // Accept
    $this->actingAs($designer, 'sanctum')->postJson('/graphql', [
        'query' => '
            mutation ($input: RespondToOrderInput!) {
                respondToOrder(input: $input) { id }
            }
        ',
        'variables' => [
            'input' => ['orderId' => $order->id, 'action' => 'accept', 'acceptedPrice' => 50000],
        ],
    ]);

    // Deposit must be paid before advancing to fabric_ready
    \App\Models\Payment::factory()->deposit()->success()->create([
        'order_id' => $order->id,
        'payer_id' => $client->id,
        'amount' => 25000,
    ]);

    // Advance to fabric_ready
    $this->actingAs($designer, 'sanctum')->postJson('/graphql', [
        'query' => '
            mutation ($input: UpdateOrderStatusInput!) {
                updateOrderStatus(input: $input) { id }
            }
        ',
        'variables' => [
            'input' => ['orderId' => $order->id, 'status' => 'fabric_ready'],
        ],
    ]);

    $order->refresh();
    expect($order->updates)->toHaveCount(2);
    expect($order->updates->first()->from_status->value)->toBe('pending');
    expect($order->updates->first()->to_status->value)->toBe('confirmed');
});

it('accepts a recorded offline payment as the deposit when advancing to fabric_ready', function () {
    $designer = User::factory()->designer()->create();
    $client = User::factory()->client()->create();
    $order = createPendingOrder(client: $client, designer: $designer);

    $this->actingAs($designer, 'sanctum')->postJson('/graphql', [
        'query' => '
            mutation ($input: RespondToOrderInput!) {
                respondToOrder(input: $input) { id }
            }
        ',
        'variables' => [
            'input' => ['orderId' => $order->id, 'action' => 'accept', 'acceptedPrice' => 50000],
        ],
    ])->assertOk();

    \App\Models\ExternalPayment::factory()->confirmed()->create([
        'order_id' => $order->id,
        'amount' => 15000,
        'recorded_by' => $designer->id,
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

it('still gates fabric_ready with DEPOSIT_NOT_PAID when neither online nor offline payment exists', function () {
    $designer = User::factory()->designer()->create();
    $client = User::factory()->client()->create();
    $order = createPendingOrder(client: $client, designer: $designer);

    $this->actingAs($designer, 'sanctum')->postJson('/graphql', [
        'query' => '
            mutation ($input: RespondToOrderInput!) {
                respondToOrder(input: $input) { id }
            }
        ',
        'variables' => [
            'input' => ['orderId' => $order->id, 'action' => 'accept', 'acceptedPrice' => 50000],
        ],
    ])->assertOk();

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
    expect($response->json('errors.0.extensions.code'))->toBe('DEPOSIT_NOT_PAID');
});

it('requires authentication for order mutations', function () {
    $order = createPendingOrder();

    $response = $this->postJson('/graphql', [
        'query' => '
            mutation ($input: RespondToOrderInput!) {
                respondToOrder(input: $input) { id }
            }
        ',
        'variables' => [
            'input' => ['orderId' => $order->id, 'action' => 'accept'],
        ],
    ]);

    $response->assertOk();
    expect($response->json('errors'))->not->toBeNull();
});
