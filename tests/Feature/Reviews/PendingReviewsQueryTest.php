<?php

declare(strict_types=1);

use App\Enums\OrderStatus;
use App\Models\Order;
use App\Models\Review;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('returns delivered orders the authenticated client has not reviewed', function () {
    $client = User::factory()->client()->create();
    $designer = User::factory()->designer()->create();

    $pending = Order::factory()->create([
        'client_id' => $client->id,
        'designer_id' => $designer->id,
        'status' => OrderStatus::Delivered->value,
        'delivered_at' => now()->subDay(),
    ]);

    $alreadyReviewed = Order::factory()->create([
        'client_id' => $client->id,
        'designer_id' => $designer->id,
        'status' => OrderStatus::Delivered->value,
        'delivered_at' => now()->subDays(2),
    ]);
    Review::factory()->create([
        'order_id' => $alreadyReviewed->id,
        'reviewer_id' => $client->id,
        'designer_id' => $designer->id,
        'rating' => 5,
    ]);

    // Active (not delivered); must not surface.
    Order::factory()->create([
        'client_id' => $client->id,
        'designer_id' => $designer->id,
        'status' => OrderStatus::Cutting->value,
    ]);

    $response = $this->actingAs($client, 'sanctum')->postJson('/graphql', [
        'query' => 'query { pendingReviews { id } }',
    ]);

    $response->assertOk()->assertJsonMissingPath('errors');
    $ids = collect($response->json('data.pendingReviews'))->pluck('id');
    expect($ids)->toHaveCount(1)
        ->and($ids[0])->toBe($pending->id);
});

it('does not leak orders from another user', function () {
    $clientA = User::factory()->client()->create();
    $clientB = User::factory()->client()->create();
    $designer = User::factory()->designer()->create();

    Order::factory()->create([
        'client_id' => $clientB->id,
        'designer_id' => $designer->id,
        'status' => OrderStatus::Delivered->value,
        'delivered_at' => now()->subDay(),
    ]);

    $response = $this->actingAs($clientA, 'sanctum')->postJson('/graphql', [
        'query' => 'query { pendingReviews { id } }',
    ]);

    $response->assertOk()->assertJsonMissingPath('errors');
    expect($response->json('data.pendingReviews'))->toBe([]);
});

it('rejects an unauthenticated caller via @guard', function () {
    $response = $this->postJson('/graphql', [
        'query' => 'query { pendingReviews { id } }',
    ]);

    $response->assertOk();
    expect($response->json('data.pendingReviews'))->toBeNull();
    expect($response->json('errors'))->not->toBeEmpty();
});

it('excludes orders delivered before the submission window', function () {
    config()->set('reviews.submission_window_days', 30);
    $client = User::factory()->client()->create();
    $designer = User::factory()->designer()->create();

    Order::factory()->create([
        'client_id' => $client->id,
        'designer_id' => $designer->id,
        'status' => OrderStatus::Delivered->value,
        'delivered_at' => now()->subDays(45),
    ]);

    $response = $this->actingAs($client, 'sanctum')->postJson('/graphql', [
        'query' => 'query { pendingReviews { id } }',
    ]);

    $response->assertOk()->assertJsonMissingPath('errors');
    expect($response->json('data.pendingReviews'))->toBe([]);
});
