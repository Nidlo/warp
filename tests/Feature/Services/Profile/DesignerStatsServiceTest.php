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

it('returns zeros for a brand-new designer, with a lenient 100% on-time', function () {
    $stats = $this->service->forUser($this->designer->id);

    // Everything is zero except on-time: a designer with no track record
    // reads a forgiving 1.0 (100%) so a thin/empty sample never suppresses
    // their visibility. avgTurnaroundDays is null (nothing to average).
    expect($stats->ratingAvg)->toBe(0.0)
        ->and($stats->totalReviews)->toBe(0)
        ->and($stats->ordersCompleted)->toBe(0)
        ->and($stats->activeOrders)->toBe(0)
        ->and($stats->onTimeRate)->toBe(1.0)
        ->and($stats->responseTimeAvg)->toBeNull()
        ->and($stats->avgTurnaroundDays)->toBeNull();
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

it('counts only Confirmed through Finishing as active (excludes Pending, Paused, terminal)', function () {
    // Excluded: Pending (designer hasn't accepted), Paused (work on hold),
    // Ready/Delivered (designer-done or client-confirmed), Cancelled,
    // Declined. None of these are work currently in the designer's hands.
    $notActive = [
        OrderStatus::Pending,
        OrderStatus::Paused,
        OrderStatus::Ready,
        OrderStatus::Delivered,
        OrderStatus::Cancelled,
        OrderStatus::Declined,
    ];
    foreach ($notActive as $status) {
        Order::factory()->create([
            'designer_id' => $this->designer->id,
            'client_id' => $this->client->id,
            'status' => $status->value,
        ]);
    }

    // Included: every status between Confirmed and Finishing inclusive.
    $active = [
        OrderStatus::Confirmed,
        OrderStatus::FabricReady,
        OrderStatus::Cutting,
        OrderStatus::Sewing,
        OrderStatus::Finishing,
    ];
    foreach ($active as $status) {
        Order::factory()->create([
            'designer_id' => $this->designer->id,
            'client_id' => $this->client->id,
            'status' => $status->value,
        ]);
    }

    expect($this->service->forUser($this->designer->id)->activeOrders)->toBe(5);
});

it('does not let cancelled, declined or paused orders affect onTimeRate', function () {
    // Score the true fraction (bypass cold-start masking) and put the late
    // order well beyond the grace window so it counts as a genuine miss.
    config()->set('designer_stats.on_time.min_orders_for_rate', 1);

    // Two orders that genuinely finished - one on time, one late.
    $deadline = now()->subDays(10);
    Order::factory()->create([
        'designer_id' => $this->designer->id,
        'client_id' => $this->client->id,
        'status' => OrderStatus::Ready->value,
        'deadline' => $deadline,
        'ready_at' => $deadline->copy()->subDay(),
    ]);
    Order::factory()->create([
        'designer_id' => $this->designer->id,
        'client_id' => $this->client->id,
        'status' => OrderStatus::Delivered->value,
        'deadline' => $deadline,
        'ready_at' => $deadline->copy()->addDays(5),
        'delivered_at' => $deadline->copy()->addDays(6),
    ]);

    // Noise that should NOT enter the rate. Each has a missed deadline,
    // so if it slipped into the denominator the rate would drop.
    foreach ([OrderStatus::Cancelled, OrderStatus::Declined, OrderStatus::Paused] as $status) {
        Order::factory()->create([
            'designer_id' => $this->designer->id,
            'client_id' => $this->client->id,
            'status' => $status->value,
            'deadline' => $deadline,
            'ready_at' => $deadline->copy()->addDays(7),
        ]);
    }

    // 1 of 2 finished on time = 0.5. The 3 noise rows are ignored.
    expect($this->service->forUser($this->designer->id)->onTimeRate)->toBe(0.5);
});

it('computes onTimeRate from ready_at vs deadline (designer punctuality, not client confirmation)', function () {
    // Score the true fraction (bypass cold-start masking).
    config()->set('designer_stats.on_time.min_orders_for_rate', 1);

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
    // 1 late: ready_at sits beyond deadline + grace window (now well past).
    Order::factory()->create([
        'designer_id' => $this->designer->id,
        'client_id' => $this->client->id,
        'status' => OrderStatus::Delivered->value,
        'ready_at' => now(),
        'delivered_at' => now()->addDay(),
        'deadline' => now()->subDays(5),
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

it('masks a thin sample with a lenient 100% on-time (cold start)', function () {
    config()->set('designer_stats.on_time.min_orders_for_rate', 5);

    // A single, badly-late order. Below the min-orders bar the public rate
    // still reads 100% so one early miss does not brand a new designer.
    Order::factory()->create([
        'designer_id' => $this->designer->id,
        'client_id' => $this->client->id,
        'status' => OrderStatus::Delivered->value,
        'deadline' => now()->subDays(10),
        'ready_at' => now(),
        'delivered_at' => now(),
    ]);

    expect($this->service->forUser($this->designer->id)->onTimeRate)->toBe(1.0);
});

it('counts an order within the grace window as on time', function () {
    config()->set('designer_stats.on_time.min_orders_for_rate', 1);
    config()->set('designer_stats.on_time.grace_hours', 48);

    // 24h late -> inside the 48h grace -> on time.
    Order::factory()->create([
        'designer_id' => $this->designer->id,
        'client_id' => $this->client->id,
        'status' => OrderStatus::Ready->value,
        'deadline' => now()->subDays(3),
        'ready_at' => now()->subDays(3)->addHours(24),
    ]);

    expect($this->service->forUser($this->designer->id)->onTimeRate)->toBe(1.0);
});

it('averages turnaround in days from creation to ready_at over finished orders', function () {
    Order::factory()->create([
        'designer_id' => $this->designer->id,
        'client_id' => $this->client->id,
        'status' => OrderStatus::Ready->value,
        'created_at' => now()->subDays(10),
        'ready_at' => now()->subDays(6), // 4 days
        'deadline' => now()->subDays(5),
    ]);
    Order::factory()->create([
        'designer_id' => $this->designer->id,
        'client_id' => $this->client->id,
        'status' => OrderStatus::Delivered->value,
        'created_at' => now()->subDays(20),
        'ready_at' => now()->subDays(14), // 6 days
        'deadline' => now()->subDays(13),
        'delivered_at' => now()->subDays(13),
    ]);

    expect($this->service->forUser($this->designer->id)->avgTurnaroundDays)->toBe(5.0);
});

it('flags a designer with genuinely poor on-time over a meaningful sample', function () {
    config()->set('designer_stats.performance_flag.min_orders', 10);
    config()->set('designer_stats.performance_flag.on_time_threshold', 0.60);

    // 10 orders, only 4 on time (40%) -> below 60% over the 10-order bar.
    Order::factory()->count(4)->create([
        'designer_id' => $this->designer->id,
        'client_id' => $this->client->id,
        'status' => OrderStatus::Delivered->value,
        'deadline' => now()->subDays(5),
        'ready_at' => now()->subDays(6),
        'delivered_at' => now()->subDays(5),
    ]);
    Order::factory()->count(6)->create([
        'designer_id' => $this->designer->id,
        'client_id' => $this->client->id,
        'status' => OrderStatus::Delivered->value,
        'deadline' => now()->subDays(10),
        'ready_at' => now(),
        'delivered_at' => now(),
    ]);

    expect($this->service->performanceFlagReason($this->designer->id))
        ->toContain('below 60% threshold');
});

it('does not flag a poor rate on a thin sample', function () {
    config()->set('designer_stats.performance_flag.min_orders', 10);

    // Only 3 finished orders, all late: too few to flag.
    Order::factory()->count(3)->create([
        'designer_id' => $this->designer->id,
        'client_id' => $this->client->id,
        'status' => OrderStatus::Delivered->value,
        'deadline' => now()->subDays(10),
        'ready_at' => now(),
        'delivered_at' => now(),
    ]);

    expect($this->service->performanceFlagReason($this->designer->id))->toBeNull();
});
