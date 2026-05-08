<?php

declare(strict_types=1);

use App\Models\Measurement;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    config()->set('services.fitscan.url', 'http://fitscan.test');
    config()->set('services.fitscan.api_key', 'test-key');
    config()->set('services.fitscan.timeout', 5);
});

it('returns null for myStyleProfile before generation', function () {
    $user = User::factory()->client()->create();

    $response = $this->actingAs($user, 'sanctum')->postJson('/graphql', [
        'query' => 'query { myStyleProfile { bodyShape } }',
    ]);

    $response->assertSuccessful();
    expect($response->json('data.myStyleProfile'))->toBeNull();
});

it('generates a style profile by calling Fitscan and persists it on the user', function () {
    $user = User::factory()->client()->create();
    $measurement = Measurement::factory()->create(['user_id' => $user->id]);

    Http::fake([
        'fitscan.test/api/v1/style/classify' => Http::response([
            'body_shape' => 'hourglass',
            'body_shape_confidence' => 0.82,
            'flattering_silhouettes' => ['wrap dress', 'fitted bodice', 'high-waist skirt'],
            'color_palette' => ['#1a1612', '#d68a4f', '#fbf7f0'],
            'fabric_recommendations' => ['silk', 'ankara', 'linen'],
            'recommended_specializations' => ['kaba_and_slit'],
            'summary' => 'Your hourglass shape suits structured silhouettes.',
            'from_fallback' => false,
        ]),
    ]);

    $response = $this->actingAs($user, 'sanctum')->postJson('/graphql', [
        'query' => 'mutation Gen($id: ID!) {
            generateStyleProfile(measurementId: $id) {
                bodyShape
                bodyShapeConfidence
                flatteringSilhouettes
                colorPalette
                summary
                fromFallback
            }
        }',
        'variables' => ['id' => $measurement->id],
    ]);

    $response->assertSuccessful();
    expect($response->json('data.generateStyleProfile.bodyShape'))->toBe('hourglass');
    expect($response->json('data.generateStyleProfile.bodyShapeConfidence'))->toBe(0.82);
    expect($response->json('data.generateStyleProfile.fromFallback'))->toBeFalse();

    // Persisted on the user model
    $fresh = $user->fresh();
    expect($fresh->style_profile)->toBeArray();
    expect($fresh->style_profile['body_shape'])->toBe('hourglass');
    expect($fresh->style_profile_generated_at)->not->toBeNull();

    // Confirm Fitscan was called with the right shape
    Http::assertSent(fn ($request) => $request->url() === 'http://fitscan.test/api/v1/style/classify'
        && $request['subject_id'] === $user->id
        && $request->hasHeader('X-API-Key', 'test-key'));
});

it('rejects measurements that do not belong to the user', function () {
    $user = User::factory()->client()->create();
    $otherUser = User::factory()->client()->create();
    $measurement = Measurement::factory()->create(['user_id' => $otherUser->id]);

    $response = $this->actingAs($user, 'sanctum')->postJson('/graphql', [
        'query' => 'mutation Gen($id: ID!) {
            generateStyleProfile(measurementId: $id) { bodyShape }
        }',
        'variables' => ['id' => $measurement->id],
    ]);

    $response->assertSuccessful();
    expect($response->json('errors.0.message'))->toBe('Measurement not found.');
});

it('returns a friendly error when Fitscan is unreachable', function () {
    $user = User::factory()->client()->create();
    $measurement = Measurement::factory()->create(['user_id' => $user->id]);

    Http::fake([
        'fitscan.test/api/v1/style/classify' => Http::response('boom', 503),
    ]);

    $response = $this->actingAs($user, 'sanctum')->postJson('/graphql', [
        'query' => 'mutation Gen($id: ID!) {
            generateStyleProfile(measurementId: $id) { bodyShape }
        }',
        'variables' => ['id' => $measurement->id],
    ]);

    $response->assertSuccessful();
    expect($response->json('errors.0.message'))->toContain('HTTP 503');
});

it('filters out specialization slugs Claude invents that are not in the platform table', function () {
    \App\Models\Specialization::create([
        'name' => 'Kaba & Slit',
        'slug' => 'kaba_and_slit',
        'is_default' => true,
    ]);
    $user = User::factory()->client()->create();
    $measurement = Measurement::factory()->create(['user_id' => $user->id]);

    Http::fake([
        'fitscan.test/api/v1/style/classify' => Http::response([
            'body_shape' => 'rectangle',
            'body_shape_confidence' => 0.7,
            'flattering_silhouettes' => ['a-line dress'],
            'color_palette' => ['#1a1612'],
            'fabric_recommendations' => ['ankara'],
            // Claude invents 'avant_garde' (not in our DB) and includes a
            // legitimate slug. We expect only the legitimate one to persist.
            'recommended_specializations' => ['avant_garde', 'kaba_and_slit'],
            'summary' => 'Defensive filtering test.',
            'from_fallback' => false,
        ]),
    ]);

    $response = $this->actingAs($user, 'sanctum')->postJson('/graphql', [
        'query' => 'mutation Gen($id: ID!) {
            generateStyleProfile(measurementId: $id) { recommendedSpecializations }
        }',
        'variables' => ['id' => $measurement->id],
    ]);

    $response->assertSuccessful();
    expect($response->json('data.generateStyleProfile.recommendedSpecializations'))
        ->toBe(['kaba_and_slit']);
});

it('persists a fallback profile when Fitscan returns a malformed body', function () {
    $user = User::factory()->client()->create();
    $measurement = Measurement::factory()->create(['user_id' => $user->id]);

    Http::fake([
        // Missing required `body_shape` field — service should swap in
        // the deterministic fallback rather than throwing.
        'fitscan.test/api/v1/style/classify' => Http::response([
            'wrong_shape' => 'oops',
        ]),
    ]);

    $response = $this->actingAs($user, 'sanctum')->postJson('/graphql', [
        'query' => 'mutation Gen($id: ID!) {
            generateStyleProfile(measurementId: $id) {
                bodyShape
                fromFallback
                summary
            }
        }',
        'variables' => ['id' => $measurement->id],
    ]);

    $response->assertSuccessful();
    expect($response->json('data.generateStyleProfile.fromFallback'))->toBeTrue();
    expect($response->json('data.generateStyleProfile.bodyShape'))->toBe('rectangle');
    expect($response->json('errors'))->toBeNull();
});

it('returns the persisted profile via myStyleProfile after generation', function () {
    $user = User::factory()->client()->create([
        'style_profile' => [
            'body_shape' => 'pear',
            'body_shape_confidence' => 0.7,
            'flattering_silhouettes' => ['a-line dress'],
            'color_palette' => ['#1a1612'],
            'fabric_recommendations' => ['ankara'],
            'recommended_specializations' => [],
            'summary' => 'Pear-shape summary.',
            'from_fallback' => false,
        ],
        'style_profile_generated_at' => now(),
    ]);

    $response = $this->actingAs($user, 'sanctum')->postJson('/graphql', [
        'query' => 'query { myStyleProfile { bodyShape summary } }',
    ]);

    $response->assertSuccessful();
    expect($response->json('data.myStyleProfile.bodyShape'))->toBe('pear');
    expect($response->json('data.myStyleProfile.summary'))->toBe('Pear-shape summary.');
});
