<?php

declare(strict_types=1);

use App\Models\DesignerProfile;
use App\Models\Order;
use App\Models\Review;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/**
 * Reviews are public. Nothing reachable from a review may expose the
 * order behind it or the reviewer's private data.
 */
function publicReviewFixture(): array
{
    $designer = User::factory()->create();
    DesignerProfile::factory()->create(['user_id' => $designer->id]);
    $client = User::factory()->create([
        'height_cm' => 168,
        'tour_progress' => ['home' => 'completed'],
        'terms_accepted_version' => '2026-05',
        'terms_accepted_at' => now(),
        'onboarded_at' => now(),
        'phone_verified_at' => now(),
    ]);
    $order = Order::factory()->create([
        'client_id' => $client->id,
        'designer_id' => $designer->id,
    ]);
    $review = Review::factory()->create([
        'order_id' => $order->id,
        'reviewer_id' => $client->id,
        'designer_id' => $designer->id,
    ]);

    return [$designer, $client, $review];
}

it('does not expose the order behind a public review', function (): void {
    [$designer] = publicReviewFixture();

    $response = $this->postJson('/graphql', [
        'query' => 'query ($id: ID!) {
            designerReviews(designerId: $id) { data { id order { id clientPhone } } }
        }',
        'variables' => ['id' => $designer->id],
    ]);

    expect($response->json('errors.0.message'))
        ->toContain('Cannot query field "order" on type "ReviewType"');
    expect($response->json('data'))->toBeNull();
});

it('does not expose reviews, and through them orders, on the public designer profile', function (): void {
    [$designer] = publicReviewFixture();
    $slug = $designer->designerProfile->slug;

    $response = $this->postJson('/graphql', [
        'query' => 'query ($slug: String!) {
            designer(slug: $slug) { designerProfile { reviews { order { id } } } }
        }',
        'variables' => ['slug' => $slug],
    ]);

    expect($response->json('errors.0.message'))
        ->toContain('Cannot query field "reviews" on type "DesignerProfile"');
});

it('hides the reviewer\'s private fields from anonymous visitors', function (): void {
    [$designer] = publicReviewFixture();

    $response = $this->postJson('/graphql', [
        'query' => 'query ($id: ID!) {
            designerReviews(designerId: $id) {
                data { reviewer {
                    fullName heightCm tourProgress termsAcceptedVersion termsAcceptedAt
                    onboardedAt phoneVerifiedAt emailVerifiedAt
                } }
            }
        }',
        'variables' => ['id' => $designer->id],
    ]);

    $response->assertOk()->assertJsonMissingPath('errors');
    $reviewer = $response->json('data.designerReviews.data.0.reviewer');

    expect($reviewer['fullName'])->not->toBeNull()
        ->and($reviewer['heightCm'])->toBeNull()
        ->and($reviewer['tourProgress'])->toBeNull()
        ->and($reviewer['termsAcceptedVersion'])->toBeNull()
        ->and($reviewer['termsAcceptedAt'])->toBeNull()
        ->and($reviewer['onboardedAt'])->toBeNull()
        ->and($reviewer['phoneVerifiedAt'])->toBeNull()
        ->and($reviewer['emailVerifiedAt'])->toBeNull();
});

it('hides the reviewer\'s private fields from the reviewed designer too', function (): void {
    [$designer] = publicReviewFixture();

    $response = $this->actingAs($designer)->postJson('/graphql', [
        'query' => 'query ($id: ID!) {
            designerReviews(designerId: $id) { data { reviewer { heightCm tourProgress } } }
        }',
        'variables' => ['id' => $designer->id],
    ]);

    $reviewer = $response->json('data.designerReviews.data.0.reviewer');
    expect($reviewer['heightCm'])->toBeNull()
        ->and($reviewer['tourProgress'])->toBeNull();
});

it('still returns the user\'s own private fields to themselves', function (): void {
    [, $client] = publicReviewFixture();

    $response = $this->actingAs($client)->postJson('/graphql', [
        'query' => '{ me { heightCm tourProgress termsAcceptedVersion onboardedAt } }',
    ]);

    $response->assertOk()->assertJsonMissingPath('errors');
    $me = $response->json('data.me');
    expect($me['heightCm'])->toBe(168)
        ->and($me['tourProgress'])->toBe(['home' => 'completed'])
        ->and($me['termsAcceptedVersion'])->toBe('2026-05')
        ->and($me['onboardedAt'])->not->toBeNull();
});
