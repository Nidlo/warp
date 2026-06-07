<?php

declare(strict_types=1);

use App\Enums\OrderStatus;
use App\Models\Conversation;
use App\Models\DesignerProfile;
use App\Models\Message;
use App\Models\Order;
use App\Models\Review;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/**
 * GraphQL integration: the `designer(slug)` query must return real,
 * non-zero stats for an active designer. Mirrors what the public profile
 * page renders so the fix is verified at the resolver boundary the FE
 * actually consumes.
 */
it('returns live track-record metrics on the designer query', function () {
    $designer = User::factory()->designer()->create();
    $profile = DesignerProfile::factory()->complete()->create([
        'user_id' => $designer->id,
    ]);
    $client = User::factory()->client()->create();

    // Score the true on-time fraction at the resolver boundary (bypass the
    // cold-start masking that would otherwise show 100% on this thin sample).
    config()->set('designer_stats.on_time.min_orders_for_rate', 1);

    // 2 delivered orders, both on-time. The on-time calc looks at
    // `ready_at` (designer's complete-the-work timestamp) vs `deadline`,
    // NOT `delivered_at` (which depends on the client picking up).
    // Switched in commit e04b0a4 - stamping ready_at on both delivered
    // and ready completions to satisfy the new logic.
    Order::factory()->count(2)->create([
        'designer_id' => $designer->id,
        'client_id' => $client->id,
        'status' => OrderStatus::Delivered->value,
        'ready_at' => now()->subDays(2),
        'delivered_at' => now()->subDays(2),
        'deadline' => now()->subDay(),
    ]);
    // 1 delivered late (ready_at past deadline + grace window)
    Order::factory()->create([
        'designer_id' => $designer->id,
        'client_id' => $client->id,
        'status' => OrderStatus::Delivered->value,
        'ready_at' => now(),
        'delivered_at' => now(),
        'deadline' => now()->subDays(5),
    ]);
    // 1 active
    Order::factory()->create([
        'designer_id' => $designer->id,
        'client_id' => $client->id,
        'status' => OrderStatus::Cutting->value,
    ]);
    // 1 cancelled (must not count anywhere)
    Order::factory()->create([
        'designer_id' => $designer->id,
        'client_id' => $client->id,
        'status' => OrderStatus::Cancelled->value,
    ]);

    Review::factory()->create([
        'designer_id' => $designer->id,
        'reviewer_id' => $client->id,
        'rating' => 4,
    ]);
    Review::factory()->create([
        'designer_id' => $designer->id,
        'reviewer_id' => $client->id,
        'rating' => 5,
    ]);

    // Conversation with measurable response time
    $convOrder = Order::factory()->create([
        'designer_id' => $designer->id,
        'client_id' => $client->id,
    ]);
    $conversation = Conversation::factory()->create([
        'order_id' => $convOrder->id,
        'designer_id' => $designer->id,
        'client_id' => $client->id,
    ]);
    Message::factory()->create([
        'conversation_id' => $conversation->id,
        'sender_id' => $client->id,
        'created_at' => now()->subMinutes(90),
    ]);
    Message::factory()->create([
        'conversation_id' => $conversation->id,
        'sender_id' => $designer->id,
        'created_at' => now()->subMinutes(45),
    ]);

    $response = $this->postJson('/graphql', [
        'query' => '
            query ($slug: String!) {
                designer(slug: $slug) {
                    designerProfile {
                        ratingAvg
                        totalReviews
                        ordersCompleted
                        activeOrders
                        onTimeRate
                        responseTimeAvg
                    }
                }
            }
        ',
        'variables' => ['slug' => $profile->slug],
    ]);

    $response->assertOk();
    $response->assertJsonMissingPath('errors');

    $stats = $response->json('data.designer.designerProfile');
    expect($stats['ordersCompleted'])->toBe(3)
        ->and($stats['activeOrders'])->toBe(1) // only the Cutting order; the conv anchor is Pending and Pending is no longer active
        ->and($stats['totalReviews'])->toBe(2)
        ->and($stats['ratingAvg'])->toBe(4.5)
        ->and($stats['onTimeRate'])->toBeGreaterThanOrEqual(0.6666)
        ->and($stats['onTimeRate'])->toBeLessThanOrEqual(0.6667)
        ->and($stats['responseTimeAvg'])->toBe(45);
});

it('zeros all stats when the designer hides the stats section', function () {
    $designer = User::factory()->designer()->create();
    $profile = DesignerProfile::factory()->complete()->create([
        'user_id' => $designer->id,
        'public_visibility' => ['stats' => false],
    ]);
    $client = User::factory()->client()->create();

    Order::factory()->count(3)->create([
        'designer_id' => $designer->id,
        'client_id' => $client->id,
        'status' => OrderStatus::Delivered->value,
        'delivered_at' => now()->subDay(),
        'deadline' => now(),
    ]);
    Review::factory()->create([
        'designer_id' => $designer->id,
        'reviewer_id' => $client->id,
        'rating' => 5,
    ]);

    $response = $this->postJson('/graphql', [
        'query' => '
            query ($slug: String!) {
                designer(slug: $slug) {
                    designerProfile {
                        ratingAvg
                        totalReviews
                        ordersCompleted
                        activeOrders
                        onTimeRate
                        responseTimeAvg
                    }
                }
            }
        ',
        'variables' => ['slug' => $profile->slug],
    ]);

    $response->assertOk();
    $response->assertJsonMissingPath('errors');

    $stats = $response->json('data.designer.designerProfile');
    expect($stats['ordersCompleted'])->toBe(0)
        ->and($stats['activeOrders'])->toBe(0)
        ->and($stats['totalReviews'])->toBe(0)
        ->and((float) $stats['ratingAvg'])->toBe(0.0)
        ->and((float) $stats['onTimeRate'])->toBe(0.0)
        ->and($stats['responseTimeAvg'])->toBeNull();
});
