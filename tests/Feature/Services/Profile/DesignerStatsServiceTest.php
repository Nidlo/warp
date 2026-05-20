<?php

declare(strict_types=1);

use App\Enums\OrderStatus;
use App\Models\Conversation;
use App\Models\DesignerProfile;
use App\Models\Message;
use App\Models\Order;
use App\Models\Review;
use App\Models\User;
use App\Services\Profile\DesignerStatsService;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->service = new DesignerStatsService;
    $this->designer = User::factory()->designer()->create();
    DesignerProfile::factory()->create(['user_id' => $this->designer->id]);
    $this->client = User::factory()->client()->create();
});

it('returns zeros for a brand-new designer', function () {
    $stats = $this->service->forUser($this->designer->id);

    expect($stats->ratingAvg)->toBe(0.0)
        ->and($stats->totalReviews)->toBe(0)
        ->and($stats->ordersCompleted)->toBe(0)
        ->and($stats->activeOrders)->toBe(0)
        ->and($stats->onTimeRate)->toBe(0.0)
        ->and($stats->responseTimeAvg)->toBeNull();
});

it('counts delivered orders into ordersCompleted', function () {
    Order::factory()->count(3)->create([
        'designer_id' => $this->designer->id,
        'client_id' => $this->client->id,
        'status' => OrderStatus::Delivered->value,
        'delivered_at' => now()->subDay(),
        'deadline' => now()->addDay(),
    ]);
    Order::factory()->create([
        'designer_id' => $this->designer->id,
        'client_id' => $this->client->id,
        'status' => OrderStatus::Cancelled->value,
    ]);

    expect($this->service->forUser($this->designer->id)->ordersCompleted)->toBe(3);
});

it('excludes terminal states from activeOrders', function () {
    $terminal = [
        OrderStatus::Delivered,
        OrderStatus::Cancelled,
        OrderStatus::Declined,
    ];
    foreach ($terminal as $status) {
        Order::factory()->create([
            'designer_id' => $this->designer->id,
            'client_id' => $this->client->id,
            'status' => $status->value,
        ]);
    }
    $active = [
        OrderStatus::Pending,
        OrderStatus::Confirmed,
        OrderStatus::Cutting,
        OrderStatus::Sewing,
    ];
    foreach ($active as $status) {
        Order::factory()->create([
            'designer_id' => $this->designer->id,
            'client_id' => $this->client->id,
            'status' => $status->value,
        ]);
    }

    expect($this->service->forUser($this->designer->id)->activeOrders)->toBe(4);
});

it('computes onTimeRate from ready_at vs deadline (designer punctuality, not client confirmation)', function () {
    // 2 on-time (designer hit ready before or exactly on deadline)
    Order::factory()->create([
        'designer_id' => $this->designer->id,
        'client_id' => $this->client->id,
        'status' => OrderStatus::Delivered->value,
        'ready_at' => now()->subDays(2),
        'delivered_at' => now()->subDay(),
        'deadline' => now()->subDay(),
    ]);
    Order::factory()->create([
        'designer_id' => $this->designer->id,
        'client_id' => $this->client->id,
        'status' => OrderStatus::Ready->value,
        'ready_at' => now()->subDay(),
        'deadline' => now()->subDay(),
    ]);
    // 1 late (designer missed their own deadline at ready_at)
    Order::factory()->create([
        'designer_id' => $this->designer->id,
        'client_id' => $this->client->id,
        'status' => OrderStatus::Delivered->value,
        'ready_at' => now(),
        'delivered_at' => now()->addDay(),
        'deadline' => now()->subDays(2),
    ]);

    expect($this->service->forUser($this->designer->id)->onTimeRate)
        ->toBeGreaterThanOrEqual(0.6666)
        ->toBeLessThanOrEqual(0.6667);
});

it('averages rating across this designer reviews only', function () {
    $other = User::factory()->designer()->create();
    DesignerProfile::factory()->create(['user_id' => $other->id]);

    Review::factory()->create([
        'designer_id' => $this->designer->id,
        'reviewer_id' => $this->client->id,
        'rating' => 5,
    ]);
    Review::factory()->create([
        'designer_id' => $this->designer->id,
        'reviewer_id' => $this->client->id,
        'rating' => 3,
    ]);
    // Belongs to a different designer; must not leak in.
    Review::factory()->create([
        'designer_id' => $other->id,
        'reviewer_id' => $this->client->id,
        'rating' => 1,
    ]);

    $stats = $this->service->forUser($this->designer->id);
    expect($stats->ratingAvg)->toBe(4.0)
        ->and($stats->totalReviews)->toBe(2);
});

it('computes responseTimeAvg from first-client-message to first-designer-reply', function () {
    $order = Order::factory()->create([
        'designer_id' => $this->designer->id,
        'client_id' => $this->client->id,
    ]);
    $conversation = Conversation::factory()->create([
        'order_id' => $order->id,
        'designer_id' => $this->designer->id,
        'client_id' => $this->client->id,
    ]);

    Message::factory()->create([
        'conversation_id' => $conversation->id,
        'sender_id' => $this->client->id,
        'created_at' => now()->subMinutes(60),
    ]);
    Message::factory()->create([
        'conversation_id' => $conversation->id,
        'sender_id' => $this->designer->id,
        'created_at' => now()->subMinutes(30),
    ]);

    expect($this->service->forUser($this->designer->id)->responseTimeAvg)
        ->toBe(30);
});

it('returns null responseTimeAvg when the designer never replied', function () {
    $order = Order::factory()->create([
        'designer_id' => $this->designer->id,
        'client_id' => $this->client->id,
    ]);
    $conversation = Conversation::factory()->create([
        'order_id' => $order->id,
        'designer_id' => $this->designer->id,
        'client_id' => $this->client->id,
    ]);

    Message::factory()->create([
        'conversation_id' => $conversation->id,
        'sender_id' => $this->client->id,
        'created_at' => now()->subMinutes(10),
    ]);

    expect($this->service->forUser($this->designer->id)->responseTimeAvg)
        ->toBeNull();
});
