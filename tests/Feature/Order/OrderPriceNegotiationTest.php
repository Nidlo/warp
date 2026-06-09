<?php

declare(strict_types=1);

use App\Enums\OrderStatus;
use App\Models\Order;
use App\Models\User;
use App\Services\Order\OrderService;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function makePendingOrderForNegotiation(?User $client = null, ?User $designer = null): Order
{
    $client ??= User::factory()->client()->create();
    $designer ??= User::factory()->designer()->create();

    return Order::factory()->create([
        'client_id' => $client->id,
        'designer_id' => $designer->id,
        'budget_min' => 15000,
        'budget_max' => 50000,
        'status' => OrderStatus::Pending,
    ]);
}

it('lets the client propose a price at Pending and the designer accept it', function () {
    $client = User::factory()->client()->create();
    $designer = User::factory()->designer()->create();
    $order = makePendingOrderForNegotiation($client, $designer);

    $service = app(OrderService::class);
    $service->proposePrice($order, $client, 28000, 'I can stretch to 280.');
    $order->refresh();

    expect($order->counter_price)->toBe(28000)
        ->and($order->counter_price_by)->toBe($client->id)
        ->and($order->counter_price_at)->not->toBeNull()
        ->and($order->status)->toBe(OrderStatus::Pending) // proposal alone doesn't advance
        ->and($order->confirmed_price)->toBeNull();

    $service->acceptProposedPrice($order, $designer);
    $order->refresh();

    expect($order->confirmed_price)->toBe(28000)
        ->and($order->status)->toBe(OrderStatus::Confirmed)
        ->and($order->counter_price)->toBeNull() // proposal columns cleared
        ->and($order->counter_price_by)->toBeNull();
});

it('refuses to let the proposer accept their own proposal', function () {
    $client = User::factory()->client()->create();
    $designer = User::factory()->designer()->create();
    $order = makePendingOrderForNegotiation($client, $designer);

    $service = app(OrderService::class);
    $service->proposePrice($order, $designer, 45000);

    $service->acceptProposedPrice($order->refresh(), $designer);
})->throws(Illuminate\Validation\ValidationException::class, 'cannot accept your own price proposal');

it('treats a legacy null counter_price_by as designer-initiated so the client can accept', function () {
    $client = User::factory()->client()->create();
    $designer = User::factory()->designer()->create();
    $order = makePendingOrderForNegotiation($client, $designer);

    // Simulate a pre-migration row: counter_price set, no proposer recorded.
    $order->update(['counter_price' => 60000, 'counter_message' => 'Legacy counter.']);

    app(OrderService::class)->acceptProposedPrice($order->refresh(), $client);
    $order->refresh();

    expect($order->confirmed_price)->toBe(60000)
        ->and($order->status)->toBe(OrderStatus::Confirmed);
});

it('latest proposal supersedes the previous one (back-and-forth negotiation)', function () {
    $client = User::factory()->client()->create();
    $designer = User::factory()->designer()->create();
    $order = makePendingOrderForNegotiation($client, $designer);

    $service = app(OrderService::class);
    $service->proposePrice($order, $designer, 50000, 'My quote.');
    $service->proposePrice($order->refresh(), $client, 30000, 'Counter.');
    $service->proposePrice($order->refresh(), $designer, 40000, 'Meet in the middle.');

    $order->refresh();
    expect($order->counter_price)->toBe(40000)
        ->and($order->counter_price_by)->toBe($designer->id);

    // Client accepts the latest.
    $service->acceptProposedPrice($order, $client);
    $order->refresh();
    expect($order->confirmed_price)->toBe(40000)
        ->and($order->status)->toBe(OrderStatus::Confirmed);
});

it('allows mid-production renegotiation without changing the order status', function () {
    $client = User::factory()->client()->create();
    $designer = User::factory()->designer()->create();
    $order = Order::factory()->create([
        'client_id' => $client->id,
        'designer_id' => $designer->id,
        'budget_min' => 15000,
        'budget_max' => 50000,
        'status' => OrderStatus::Cutting,
        'confirmed_price' => 40000,
    ]);

    $service = app(OrderService::class);
    // Designer needs more for unexpected material cost.
    $service->proposePrice($order, $designer, 48000, 'Fabric price went up.');
    $service->acceptProposedPrice($order->refresh(), $client);

    $order->refresh();
    expect($order->confirmed_price)->toBe(48000)
        ->and($order->status)->toBe(OrderStatus::Cutting) // status unchanged
        ->and($order->counter_price)->toBeNull();
});

it('allows a price proposal at Ready and keeps the status there on accept', function () {
    $client = User::factory()->client()->create();
    $designer = User::factory()->designer()->create();
    $order = Order::factory()->create([
        'client_id' => $client->id,
        'designer_id' => $designer->id,
        'budget_min' => 15000,
        'budget_max' => 50000,
        'status' => OrderStatus::Ready,
        'confirmed_price' => 40000,
    ]);

    $service = app(OrderService::class);
    $service->proposePrice($order, $designer, 50000, 'Last-minute additions.');
    $service->acceptProposedPrice($order->refresh(), $client);

    $order->refresh();
    expect($order->confirmed_price)->toBe(50000)
        ->and($order->status)->toBe(OrderStatus::Ready)
        ->and($order->counter_price)->toBeNull();
});

it('rejects price proposals once the order reaches a terminal state', function () {
    $client = User::factory()->client()->create();
    $designer = User::factory()->designer()->create();
    $order = Order::factory()->create([
        'client_id' => $client->id,
        'designer_id' => $designer->id,
        'budget_min' => 15000,
        'budget_max' => 50000,
        'status' => OrderStatus::Delivered,
        'confirmed_price' => 40000,
    ]);

    app(OrderService::class)->proposePrice($order, $designer, 50000);
})->throws(Illuminate\Validation\ValidationException::class, "Price cannot be (re)negotiated while the order is 'delivered'");

it('drops an in-app notification on the counter-party when a price is proposed', function () {
    $client = User::factory()->client()->create();
    $designer = User::factory()->designer()->create();
    $order = Order::factory()->create([
        'client_id' => $client->id,
        'designer_id' => $designer->id,
        'budget_min' => 15000,
        'budget_max' => 50000,
        'status' => OrderStatus::Cutting,
        'confirmed_price' => 40000,
    ]);

    app(OrderService::class)->proposePrice($order, $designer, 48000);

    $notification = $client->fresh()->notifications()->latest('created_at')->first();
    expect($notification)->not->toBeNull()
        ->and($notification->title)->toBe('New price proposed')
        ->and($notification->data['order_id'] ?? null)->toBe($order->id)
        ->and($notification->data['amount_pesewas'] ?? null)->toBe(48000)
        ->and($notification->action_url)->toBe("/orders/{$order->id}");
});

it('drops an in-app notification on the proposer when the counter-party accepts', function () {
    $client = User::factory()->client()->create();
    $designer = User::factory()->designer()->create();
    $order = Order::factory()->create([
        'client_id' => $client->id,
        'designer_id' => $designer->id,
        'budget_min' => 15000,
        'budget_max' => 50000,
        'status' => OrderStatus::Cutting,
        'confirmed_price' => 40000,
    ]);

    $service = app(OrderService::class);
    $service->proposePrice($order, $designer, 48000);
    $service->acceptProposedPrice($order->refresh(), $client);

    $notification = $designer->fresh()->notifications()
        ->where('title', 'New price accepted')
        ->latest('created_at')
        ->first();
    expect($notification)->not->toBeNull()
        ->and($notification->data['amount_pesewas'] ?? null)->toBe(48000)
        ->and($notification->action_url)->toBe("/orders/{$order->id}");
});

it('rejects a non-participant proposing or accepting', function () {
    $client = User::factory()->client()->create();
    $designer = User::factory()->designer()->create();
    $stranger = User::factory()->client()->create();
    $order = makePendingOrderForNegotiation($client, $designer);

    app(OrderService::class)->proposePrice($order, $stranger, 30000);
})->throws(Illuminate\Validation\ValidationException::class, 'Only participants');

it('rejects a zero or negative proposed price', function () {
    $client = User::factory()->client()->create();
    $designer = User::factory()->designer()->create();
    $order = makePendingOrderForNegotiation($client, $designer);

    app(OrderService::class)->proposePrice($order, $designer, 0);
})->throws(Illuminate\Validation\ValidationException::class, 'greater than zero');

it('exposes the new proposeOrderPrice + acceptProposedPrice mutations over GraphQL', function () {
    $client = User::factory()->client()->create();
    $designer = User::factory()->designer()->create();
    $order = makePendingOrderForNegotiation($client, $designer);

    // Client proposes via GraphQL.
    $proposeResp = test()->actingAs($client, 'sanctum')->postJson('/graphql', [
        'query' => '
            mutation ($input: ProposeOrderPriceInput!) {
                proposeOrderPrice(input: $input) {
                    id counterPrice counterMessage
                    counterPriceBy { id }
                }
            }
        ',
        'variables' => [
            'input' => ['orderId' => $order->id, 'amount' => 25000, 'message' => 'Tight budget.'],
        ],
    ]);
    $proposeResp->assertOk()->assertJsonMissingPath('errors');
    $proposed = $proposeResp->json('data.proposeOrderPrice');
    expect($proposed['counterPrice'])->toBe(25000)
        ->and($proposed['counterPriceBy']['id'])->toBe($client->id);

    // Designer accepts via GraphQL.
    $acceptResp = test()->actingAs($designer, 'sanctum')->postJson('/graphql', [
        'query' => '
            mutation ($orderId: ID!) {
                acceptProposedPrice(orderId: $orderId) { id status confirmedPrice }
            }
        ',
        'variables' => ['orderId' => $order->id],
    ]);
    $acceptResp->assertOk()->assertJsonMissingPath('errors');
    expect($acceptResp->json('data.acceptProposedPrice.status'))->toBe('confirmed')
        ->and($acceptResp->json('data.acceptProposedPrice.confirmedPrice'))->toBe(25000);
});

it('rejects direct confirmedPrice edits via updateOrder', function () {
    $client = User::factory()->client()->create();
    $designer = User::factory()->designer()->create();
    $order = Order::factory()->create([
        'client_id' => $client->id,
        'designer_id' => $designer->id,
        'budget_min' => 15000,
        'budget_max' => 50000,
        'status' => OrderStatus::Confirmed,
        'confirmed_price' => 40000,
    ]);

    $response = test()->actingAs($designer, 'sanctum')->postJson('/graphql', [
        'query' => '
            mutation ($input: UpdateOrderInput!) {
                updateOrder(input: $input) { id confirmedPrice }
            }
        ',
        'variables' => [
            'input' => ['orderId' => $order->id, 'confirmedPrice' => 99999],
        ],
    ]);

    // The field is removed from the input type now, so GraphQL itself
    // rejects the variable before the resolver runs.
    $response->assertOk();
    expect($response->json('errors'))->not->toBeNull();
});
