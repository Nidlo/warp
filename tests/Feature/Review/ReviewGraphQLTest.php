<?php

declare(strict_types=1);

use App\Enums\OrderStatus;
use App\Events\ReviewSubmitted;
use App\Models\DesignerProfile;
use App\Models\Order;
use App\Models\Review;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;

uses(RefreshDatabase::class);

function createDeliveredOrderForGql(?User $client = null, ?User $designer = null): Order
{
    $client ??= User::factory()->client()->create();
    $designer ??= User::factory()->designer()->create();
    DesignerProfile::factory()->create(['user_id' => $designer->id]);

    return Order::factory()->create([
        'client_id' => $client->id,
        'designer_id' => $designer->id,
        'status' => OrderStatus::Delivered,
        'delivered_at' => now(),
        'confirmed_price' => 50000,
    ]);
}

// ── Submit Review Mutation ──────────────────────────────────

it('submits review via GraphQL mutation', function () {
    Event::fake([ReviewSubmitted::class]);

    $client = User::factory()->client()->create();
    $order = createDeliveredOrderForGql(client: $client);

    $response = $this->actingAs($client, 'sanctum')->postJson('/graphql', [
        'query' => '
            mutation ($input: SubmitReviewInput!) {
                submitReview(input: $input) {
                    id rating comment designerId
                }
            }
        ',
        'variables' => [
            'input' => [
                'orderId' => $order->id,
                'rating' => 5,
                'comment' => 'Perfect fit!',
            ],
        ],
    ]);

    $response->assertOk()->assertJsonMissingPath('errors');
    $data = $response->json('data.submitReview');
    expect($data['rating'])->toBe(5)
        ->and($data['comment'])->toBe('Perfect fit!')
        ->and($data['designerId'])->toBe($order->designer_id);
});

it('returns validation error for missing rating', function () {
    $client = User::factory()->client()->create();
    $order = createDeliveredOrderForGql(client: $client);

    $response = $this->actingAs($client, 'sanctum')->postJson('/graphql', [
        'query' => '
            mutation ($input: SubmitReviewInput!) {
                submitReview(input: $input) { id rating }
            }
        ',
        'variables' => [
            'input' => [
                'orderId' => $order->id,
            ],
        ],
    ]);

    $response->assertOk();
    expect($response->json('errors'))->not->toBeNull();
});

it('returns auth error for unauthenticated user', function () {
    $order = createDeliveredOrderForGql();

    $response = $this->postJson('/graphql', [
        'query' => '
            mutation ($input: SubmitReviewInput!) {
                submitReview(input: $input) { id rating }
            }
        ',
        'variables' => [
            'input' => [
                'orderId' => $order->id,
                'rating' => 5,
            ],
        ],
    ]);

    $response->assertOk();
    expect($response->json('errors.0.message'))->toBe('Unauthenticated.');
});

// ── Designer Reviews Query ──────────────────────────────────

it('queries designer reviews with pagination', function () {
    $designer = User::factory()->designer()->create();
    DesignerProfile::factory()->create(['user_id' => $designer->id]);

    Review::factory()->count(3)->create(['designer_id' => $designer->id]);

    $response = $this->postJson('/graphql', [
        'query' => '
            query ($designerId: ID!, $first: Int, $page: Int) {
                designerReviews(designerId: $designerId, first: $first, page: $page) {
                    data { id rating comment reviewer { id firstName } }
                    paginatorInfo { count hasMorePages }
                }
            }
        ',
        'variables' => [
            'designerId' => $designer->id,
            'first' => 2,
            'page' => 1,
        ],
    ]);

    $response->assertOk()->assertJsonMissingPath('errors');
    $data = $response->json('data.designerReviews');
    expect($data['data'])->toHaveCount(2)
        ->and($data['paginatorInfo']['count'])->toBe(2)
        ->and($data['paginatorInfo']['hasMorePages'])->toBeTrue();
});

// ── Rating Breakdown Query ──────────────────────────────────

it('queries rating breakdown for designer', function () {
    $designer = User::factory()->designer()->create();

    Review::factory()->count(2)->create(['designer_id' => $designer->id, 'rating' => 5]);
    Review::factory()->count(1)->create(['designer_id' => $designer->id, 'rating' => 3]);

    $response = $this->postJson('/graphql', [
        'query' => '
            query ($designerId: ID!) {
                ratingBreakdown(designerId: $designerId) {
                    five four three two one
                }
            }
        ',
        'variables' => ['designerId' => $designer->id],
    ]);

    $response->assertOk()->assertJsonMissingPath('errors');
    $data = $response->json('data.ratingBreakdown');
    expect($data['five'])->toBe(2)
        ->and($data['three'])->toBe(1)
        ->and($data['one'])->toBe(0);
});

// ── Review on Order Detail ──────────────────────────────────

it('includes review on order detail query', function () {
    $client = User::factory()->client()->create();
    $order = createDeliveredOrderForGql(client: $client);
    Review::factory()->create([
        'order_id' => $order->id,
        'reviewer_id' => $client->id,
        'designer_id' => $order->designer_id,
        'rating' => 4,
        'comment' => 'Good quality.',
    ]);

    $response = $this->actingAs($client, 'sanctum')->postJson('/graphql', [
        'query' => '
            query ($id: ID!) {
                order(id: $id) {
                    id
                    review { id rating comment }
                }
            }
        ',
        'variables' => ['id' => $order->id],
    ]);

    $response->assertOk()->assertJsonMissingPath('errors');
    $data = $response->json('data.order.review');
    expect($data['rating'])->toBe(4)
        ->and($data['comment'])->toBe('Good quality.');
});

// ── Respond to Review ──────────────────────────────────────

it('designer responds to review via GraphQL', function () {
    $designer = User::factory()->designer()->create();
    $review = Review::factory()->create(['designer_id' => $designer->id]);

    $response = $this->actingAs($designer, 'sanctum')->postJson('/graphql', [
        'query' => '
            mutation ($reviewId: ID!, $response: String!) {
                respondToReview(reviewId: $reviewId, response: $response) {
                    id designerResponse designerRespondedAt
                }
            }
        ',
        'variables' => [
            'reviewId' => $review->id,
            'response' => 'Thank you for your kind words!',
        ],
    ]);

    $response->assertOk()->assertJsonMissingPath('errors');
    $data = $response->json('data.respondToReview');
    expect($data['designerResponse'])->toBe('Thank you for your kind words!')
        ->and($data['designerRespondedAt'])->not->toBeNull();
});

it('prevents double response via GraphQL', function () {
    $designer = User::factory()->designer()->create();
    $review = Review::factory()->withDesignerResponse()->create(['designer_id' => $designer->id]);

    $response = $this->actingAs($designer, 'sanctum')->postJson('/graphql', [
        'query' => '
            mutation ($reviewId: ID!, $response: String!) {
                respondToReview(reviewId: $reviewId, response: $response) {
                    id designerResponse
                }
            }
        ',
        'variables' => [
            'reviewId' => $review->id,
            'response' => 'Trying to respond again.',
        ],
    ]);

    $response->assertOk();
    expect($response->json('errors'))->not->toBeNull();
});

// ── reportReview moderation (BE-REVIEW-06 + REVIEW-07) ────────────────────

it('records a report and increments report_count', function () {
    $reporter = User::factory()->client()->create();
    $review = Review::factory()->create();

    $response = $this->actingAs($reporter, 'sanctum')->postJson('/graphql', [
        'query' => 'mutation ($id: ID!, $r: String!) { reportReview(reviewId: $id, reason: $r) }',
        'variables' => ['id' => $review->id, 'r' => 'Inappropriate language'],
    ]);

    $response->assertOk()->assertJsonMissingPath('errors');
    expect($response->json('data.reportReview'))->toBeTrue();

    $review->refresh();
    expect($review->report_count)->toBe(1);
    expect($review->hidden_at)->toBeNull();
    expect(\App\Models\ReviewReport::where('review_id', $review->id)->count())->toBe(1);
});

it('auto-hides the review once the report threshold is reached', function () {
    config()->set('reviews.auto_hide_threshold', 3);

    $review = Review::factory()->create();
    $reporters = User::factory()->client()->count(3)->create();

    foreach ($reporters as $reporter) {
        $this->actingAs($reporter, 'sanctum')->postJson('/graphql', [
            'query' => 'mutation ($id: ID!, $r: String!) { reportReview(reviewId: $id, reason: $r) }',
            'variables' => ['id' => $review->id, 'r' => 'Spam'],
        ])->assertOk();
    }

    $review->refresh();
    expect($review->report_count)->toBe(3);
    expect($review->hidden_at)->not->toBeNull();
    expect($review->hide_reason)->toBe('auto_threshold');
});

it('does not double-count when the same user reports twice', function () {
    $reporter = User::factory()->client()->create();
    $review = Review::factory()->create();

    $variables = ['id' => $review->id, 'r' => 'Spam'];
    $query = 'mutation ($id: ID!, $r: String!) { reportReview(reviewId: $id, reason: $r) }';

    $this->actingAs($reporter, 'sanctum')->postJson('/graphql', ['query' => $query, 'variables' => $variables])->assertOk();
    $this->actingAs($reporter, 'sanctum')->postJson('/graphql', ['query' => $query, 'variables' => $variables])->assertOk();

    $review->refresh();
    expect($review->report_count)->toBe(1);
    expect(\App\Models\ReviewReport::where('review_id', $review->id)->count())->toBe(1);
});

it('refuses self-report', function () {
    $reviewer = User::factory()->client()->create();
    $review = Review::factory()->create(['reviewer_id' => $reviewer->id]);

    $response = $this->actingAs($reviewer, 'sanctum')->postJson('/graphql', [
        'query' => 'mutation ($id: ID!, $r: String!) { reportReview(reviewId: $id, reason: $r) }',
        'variables' => ['id' => $review->id, 'r' => 'Test'],
    ]);

    $response->assertOk();
    expect($response->json('errors'))->not->toBeEmpty();
    expect($review->fresh()->report_count)->toBe(0);
});

it('hides the review from public designer-reviews query', function () {
    $designer = User::factory()->designer()->create();
    $visible = Review::factory()->create(['designer_id' => $designer->id]);
    $hidden = Review::factory()->create([
        'designer_id' => $designer->id,
        'hidden_at' => now(),
        'hide_reason' => 'auto_threshold',
    ]);

    $response = $this->postJson('/graphql', [
        'query' => '
            query ($designerId: ID!) {
                designerReviews(designerId: $designerId) {
                    data { id }
                    paginatorInfo { count }
                }
            }
        ',
        'variables' => ['designerId' => $designer->id],
    ]);

    $response->assertOk();
    $ids = collect($response->json('data.designerReviews.data'))->pluck('id')->all();
    expect($ids)->toContain($visible->id);
    expect($ids)->not->toContain($hidden->id);
});

it('rejects empty / over-long reasons', function () {
    $reporter = User::factory()->client()->create();
    $review = Review::factory()->create();

    $send = fn (string $reason) => $this->actingAs($reporter, 'sanctum')->postJson('/graphql', [
        'query' => 'mutation ($id: ID!, $r: String!) { reportReview(reviewId: $id, reason: $r) }',
        'variables' => ['id' => $review->id, 'r' => $reason],
    ]);

    expect($send('')->json('errors'))->not->toBeEmpty();
    expect($send(str_repeat('x', 201))->json('errors'))->not->toBeEmpty();
});
