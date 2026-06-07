<?php

declare(strict_types=1);

use App\Enums\OrderStatus;
use App\Models\DesignerProfile;
use App\Models\Order;
use App\Models\User;
use App\Services\Profile\DesignerStatsService;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function makeDesignerForStats(): User
{
    $designer = User::factory()->designer()->create();
    DesignerProfile::factory()->create(['user_id' => $designer->id]);

    return $designer;
}

it('counts Ready orders alongside Delivered as completed for the designer', function () {
    $designer = makeDesignerForStats();
    Order::factory()->count(2)->create([
        'designer_id' => $designer->id,
        'status' => OrderStatus::Ready->value,
    ]);
    Order::factory()->count(3)->create([
        'designer_id' => $designer->id,
        'status' => OrderStatus::Delivered->value,
    ]);
    // Production-stage orders are NOT completed yet.
    Order::factory()->count(4)->create([
        'designer_id' => $designer->id,
        'status' => OrderStatus::Sewing->value,
    ]);

    $stats = app(DesignerStatsService::class)->forUser($designer->id);

    expect($stats->ordersCompleted)->toBe(5);
});

it('excludes Ready from activeOrders - the designer is waiting on the client at that point', function () {
    $designer = makeDesignerForStats();
    Order::factory()->count(2)->create([
        'designer_id' => $designer->id,
        'status' => OrderStatus::Ready->value,
    ]);
    Order::factory()->count(3)->create([
        'designer_id' => $designer->id,
        'status' => OrderStatus::Sewing->value,
    ]);

    $stats = app(DesignerStatsService::class)->forUser($designer->id);

    expect($stats->activeOrders)->toBe(3);
});

it('excludes Pending and Paused from activeOrders - the designer is not actively working', function () {
    $designer = makeDesignerForStats();
    // Pending = designer hasn't accepted yet; Paused = work on hold.
    Order::factory()->count(2)->create([
        'designer_id' => $designer->id,
        'status' => OrderStatus::Pending->value,
    ]);
    Order::factory()->count(2)->create([
        'designer_id' => $designer->id,
        'status' => OrderStatus::Paused->value,
    ]);
    Order::factory()->count(4)->create([
        'designer_id' => $designer->id,
        'status' => OrderStatus::Cutting->value,
    ]);

    $stats = app(DesignerStatsService::class)->forUser($designer->id);

    // Only the 4 in-progress (Cutting) orders count.
    expect($stats->activeOrders)->toBe(4);
});

it('computes onTimeRate against ready_at, not delivered_at', function () {
    $designer = makeDesignerForStats();
    // Score the true fraction (bypass cold-start masking).
    config()->set('designer_stats.on_time.min_orders_for_rate', 1);
    $deadline = now()->subDays(5);

    // Ready on time (ready_at <= deadline), even though delivered_at is
    // far past the deadline because the client took a week to confirm.
    Order::factory()->create([
        'designer_id' => $designer->id,
        'status' => OrderStatus::Delivered->value,
        'deadline' => $deadline,
        'ready_at' => $deadline->copy()->subDay(),
        'delivered_at' => $deadline->copy()->addDays(4),
    ]);

    // Ready late (designer missed their deadline beyond the grace window).
    Order::factory()->create([
        'designer_id' => $designer->id,
        'status' => OrderStatus::Ready->value,
        'deadline' => $deadline,
        'ready_at' => $deadline->copy()->addDays(5),
    ]);

    $stats = app(DesignerStatsService::class)->forUser($designer->id);

    // 1 of 2 on time = 0.5.
    expect($stats->onTimeRate)->toBe(0.5);
});

it('returns a lenient 1.0 onTimeRate when nothing has been finished yet (cold start)', function () {
    $designer = makeDesignerForStats();

    expect(app(DesignerStatsService::class)->forUser($designer->id)->onTimeRate)
        ->toBe(1.0);
});
