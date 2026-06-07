<?php

declare(strict_types=1);

use App\Enums\OrderStatus;
use App\Models\DesignerProfile;
use App\Models\Order;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/**
 * Seed `count` finished orders for a designer, `onTime` of them delivered
 * before the deadline and the rest delivered well past the grace window.
 */
function seedOnTimeMix(User $designer, User $client, int $count, int $onTime): void
{
    for ($i = 0; $i < $count; $i++) {
        $late = $i >= $onTime;
        Order::factory()->create([
            'designer_id' => $designer->id,
            'client_id' => $client->id,
            'status' => OrderStatus::Delivered->value,
            'deadline' => now()->subDays($late ? 10 : 5),
            'ready_at' => $late ? now() : now()->subDays(6),
            'delivered_at' => now(),
        ]);
    }
}

beforeEach(function () {
    config()->set('designer_stats.performance_flag.min_orders', 10);
    config()->set('designer_stats.performance_flag.on_time_threshold', 0.60);
    $this->designer = User::factory()->designer()->create();
    $this->profile = DesignerProfile::factory()->create(['user_id' => $this->designer->id]);
    $this->client = User::factory()->client()->create();
});

it('raises the flag for a poor on-time rate over a meaningful sample', function () {
    seedOnTimeMix($this->designer, $this->client, 10, 4); // 40% on time

    $changed = $this->profile->syncPerformanceFlag();

    expect($changed)->toBeTrue()
        ->and($this->profile->fresh()->isPerformanceFlagged())->toBeTrue()
        ->and($this->profile->fresh()->performance_flag_reason)->toContain('below 60% threshold');
});

it('does not flag a designer in good standing', function () {
    seedOnTimeMix($this->designer, $this->client, 10, 9); // 90% on time

    $this->profile->syncPerformanceFlag();

    expect($this->profile->fresh()->isPerformanceFlagged())->toBeFalse();
});

it('clears the flag once the designer recovers', function () {
    $this->profile->forceFill([
        'performance_flagged_at' => now()->subWeek(),
        'performance_flag_reason' => 'On-time 40% over 10 completed orders (below 60% threshold)',
    ])->save();

    seedOnTimeMix($this->designer, $this->client, 10, 9); // now 90%

    $changed = $this->profile->syncPerformanceFlag();

    expect($changed)->toBeTrue()
        ->and($this->profile->fresh()->isPerformanceFlagged())->toBeFalse()
        ->and($this->profile->fresh()->performance_flag_reason)->toBeNull();
});

it('recompute command flags underperforming designers', function () {
    seedOnTimeMix($this->designer, $this->client, 10, 3); // 30% on time

    $this->artisan('designers:recompute-performance-flags')
        ->assertSuccessful();

    expect($this->profile->fresh()->isPerformanceFlagged())->toBeTrue();
});

it('recompute command dry-run does not persist', function () {
    seedOnTimeMix($this->designer, $this->client, 10, 3);

    $this->artisan('designers:recompute-performance-flags --dry-run')
        ->assertSuccessful();

    expect($this->profile->fresh()->isPerformanceFlagged())->toBeFalse();
});

it('never exposes the performance flag in the public designer query', function () {
    seedOnTimeMix($this->designer, $this->client, 10, 3);
    $this->profile->syncPerformanceFlag();
    $this->profile->refresh();

    $response = $this->postJson('/graphql', [
        'query' => '{ __type(name: "DesignerProfile") { fields { name } } }',
    ]);

    $fields = collect($response->json('data.__type.fields'))->pluck('name');
    expect($fields)->not->toContain('performanceFlaggedAt')
        ->and($fields)->not->toContain('performanceFlagReason');
});
