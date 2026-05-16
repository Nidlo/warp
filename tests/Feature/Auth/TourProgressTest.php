<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('records a completed tour on the authenticated user', function () {
    $user = User::factory()->create(['tour_progress' => []]);

    $response = $this->actingAs($user, 'sanctum')->postJson('/graphql', [
        'query' => '
            mutation ($tour: String!, $outcome: String!) {
                markTourCompleted(tour: $tour, outcome: $outcome) {
                    id
                    tourProgress
                }
            }
        ',
        'variables' => ['tour' => 'home', 'outcome' => 'completed'],
    ]);

    $response->assertOk();
    $response->assertJsonMissingPath('errors');
    expect($response->json('data.markTourCompleted.tourProgress'))
        ->toBe(['home' => 'completed']);
});

it('records a skipped tour without disturbing other entries', function () {
    $user = User::factory()->create([
        'tour_progress' => ['home' => 'completed'],
    ]);

    $response = $this->actingAs($user, 'sanctum')->postJson('/graphql', [
        'query' => 'mutation ($tour: String!, $outcome: String!) {
            markTourCompleted(tour: $tour, outcome: $outcome) { tourProgress }
        }',
        'variables' => ['tour' => 'newOrder', 'outcome' => 'skipped'],
    ]);

    $response->assertOk();
    expect($response->json('data.markTourCompleted.tourProgress'))
        ->toBe(['home' => 'completed', 'newOrder' => 'skipped']);
});

it('is idempotent: re-marking the same tour overwrites the same key', function () {
    $user = User::factory()->create([
        'tour_progress' => ['home' => 'skipped'],
    ]);

    $this->actingAs($user, 'sanctum')->postJson('/graphql', [
        'query' => 'mutation { markTourCompleted(tour: "home", outcome: "completed") { id } }',
    ]);

    expect($user->refresh()->tour_progress)->toBe(['home' => 'completed']);
});

it('accepts every tour id in the allowlist', function (string $tour) {
    $user = User::factory()->create(['tour_progress' => []]);

    $response = $this->actingAs($user, 'sanctum')->postJson('/graphql', [
        'query' => 'mutation ($tour: String!, $outcome: String!) {
            markTourCompleted(tour: $tour, outcome: $outcome) { tourProgress }
        }',
        'variables' => ['tour' => $tour, 'outcome' => 'completed'],
    ]);

    $response->assertOk();
    $response->assertJsonMissingPath('errors');
    expect($response->json('data.markTourCompleted.tourProgress'))
        ->toBe([$tour => 'completed']);
})->with([
    'home',
    'newOrder',
    'orderDetail',
    'dashboard',
    'measurements',
    'profileEdit',
    'messages',
]);

it('rejects an unknown tour id', function () {
    $user = User::factory()->create();

    $response = $this->actingAs($user, 'sanctum')->postJson('/graphql', [
        'query' => 'mutation { markTourCompleted(tour: "notARealTour", outcome: "completed") { id } }',
    ]);

    $response->assertOk();
    expect($response->json('errors.0.message'))->toContain('Unknown tour');
});

it('rejects an invalid outcome', function () {
    $user = User::factory()->create();

    $response = $this->actingAs($user, 'sanctum')->postJson('/graphql', [
        'query' => 'mutation { markTourCompleted(tour: "home", outcome: "maybe") { id } }',
    ]);

    $response->assertOk();
    expect($response->json('errors.0.message'))->toContain('completed');
});

it('refuses unauthenticated callers', function () {
    $response = $this->postJson('/graphql', [
        'query' => 'mutation { markTourCompleted(tour: "home", outcome: "completed") { id } }',
    ]);

    $response->assertOk();
    expect($response->json('errors.0.message'))->toBe('Unauthenticated.');
});
