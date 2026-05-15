<?php

declare(strict_types=1);

use App\Enums\OrderStatus;
use App\Events\ReviewSubmitted;
use App\Models\DesignerProfile;
use App\Models\Order;
use App\Models\Review;
use App\Models\User;
use App\Services\Media\ImageKitService;
use App\Services\Review\ReviewService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Event;
use Illuminate\Validation\ValidationException;

uses(RefreshDatabase::class);

function createDeliveredOrder(?User $client = null, ?User $designer = null): Order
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

// ── Submit Review ──────────────────────────────────────────

it('allows client to submit review for delivered order', function () {
    Event::fake([ReviewSubmitted::class]);

    $client = User::factory()->client()->create();
    $designer = User::factory()->designer()->create();
    $order = createDeliveredOrder(client: $client, designer: $designer);

    $service = app(ReviewService::class);
    $review = $service->submitReview($order, $client, 5, 'Excellent craftsmanship!');

    expect($review)->toBeInstanceOf(Review::class)
        ->and($review->order_id)->toBe($order->id)
        ->and($review->reviewer_id)->toBe($client->id)
        ->and($review->designer_id)->toBe($designer->id)
        ->and($review->rating)->toBe(5)
        ->and($review->comment)->toBe('Excellent craftsmanship!');
});

it('prevents non-client from submitting review', function () {
    $client = User::factory()->client()->create();
    $stranger = User::factory()->client()->create();
    $order = createDeliveredOrder(client: $client);

    $service = app(ReviewService::class);
    $service->submitReview($order, $stranger, 4, 'Nice work.');
})->throws(ValidationException::class, 'Only the client who placed this order can submit a review.');

it('prevents review on non-delivered order', function () {
    $client = User::factory()->client()->create();
    $designer = User::factory()->designer()->create();
    DesignerProfile::factory()->create(['user_id' => $designer->id]);
    $order = Order::factory()->create([
        'client_id' => $client->id,
        'designer_id' => $designer->id,
        'status' => OrderStatus::Confirmed,
    ]);

    $service = app(ReviewService::class);
    $service->submitReview($order, $client, 4);
})->throws(ValidationException::class, 'Reviews can only be submitted for delivered orders.');

it('prevents duplicate review for same order', function () {
    $client = User::factory()->client()->create();
    $order = createDeliveredOrder(client: $client);
    Review::factory()->create([
        'order_id' => $order->id,
        'reviewer_id' => $client->id,
        'designer_id' => $order->designer_id,
    ]);

    $service = app(ReviewService::class);
    $service->submitReview($order, $client, 3);
})->throws(ValidationException::class, 'You have already submitted a review for this order.');

it('validates rating must be between 1 and 5', function (int $rating) {
    $client = User::factory()->client()->create();
    $order = createDeliveredOrder(client: $client);

    $service = app(ReviewService::class);
    $service->submitReview($order, $client, $rating);
})->throws(ValidationException::class, 'Rating must be between 1 and 5.')
    ->with([0, 6, -1, 10]);

it('validates comment max 1000 characters', function () {
    $client = User::factory()->client()->create();
    $order = createDeliveredOrder(client: $client);

    $service = app(ReviewService::class);
    $service->submitReview($order, $client, 4, str_repeat('a', 1001));
})->throws(ValidationException::class, 'Comment must not exceed 1000 characters.');

it('validates max 3 photos', function () {
    $client = User::factory()->client()->create();
    $order = createDeliveredOrder(client: $client);

    $photos = array_map(
        fn () => UploadedFile::fake()->image('photo.jpg'),
        range(1, 4),
    );

    $service = app(ReviewService::class);
    $service->submitReview($order, $client, 4, null, $photos);
})->throws(ValidationException::class, 'Maximum 3 photos allowed.');

it('allows null comment (optional)', function () {
    Event::fake([ReviewSubmitted::class]);

    $client = User::factory()->client()->create();
    $order = createDeliveredOrder(client: $client);

    $service = app(ReviewService::class);
    $review = $service->submitReview($order, $client, 4);

    expect($review->comment)->toBeNull()
        ->and($review->rating)->toBe(4);
});

it('uploads photos via ImageKit on submission', function () {
    Event::fake([ReviewSubmitted::class]);

    $client = User::factory()->client()->create();
    $order = createDeliveredOrder(client: $client);

    $mockImageKit = Mockery::mock(ImageKitService::class);
    $mockImageKit->shouldReceive('upload')
        ->twice()
        ->andReturn([
            'url' => 'https://ik.imagekit.io/snad/nidlo/testing/reviews/photo.jpg',
            'thumbnail_url' => 'https://ik.imagekit.io/snad/nidlo/testing/reviews/photo_thumb.jpg',
            'public_id' => 'file_123',
            'tags' => [],
        ]);
    $this->app->instance(ImageKitService::class, $mockImageKit);

    $photos = [
        UploadedFile::fake()->image('photo1.jpg'),
        UploadedFile::fake()->image('photo2.jpg'),
    ];

    $service = app(ReviewService::class);
    $review = $service->submitReview($order, $client, 5, 'Great!', $photos);

    expect($review->photos)->toHaveCount(2)
        ->and($review->photos[0]['url'])->toContain('ik.imagekit.io');
});

// ── Rating Recalculation ──────────────────────────────────

it('recalculates designer rating_avg after submission', function () {
    Event::fake([ReviewSubmitted::class]);

    $designer = User::factory()->designer()->create();
    $profile = DesignerProfile::factory()->create(['user_id' => $designer->id]);

    // First review: rating 5
    $order1 = Order::factory()->create([
        'client_id' => User::factory()->client()->create()->id,
        'designer_id' => $designer->id,
        'status' => OrderStatus::Delivered,
        'delivered_at' => now(),
    ]);
    $client1 = User::find($order1->client_id);
    $service = app(ReviewService::class);
    $service->submitReview($order1, $client1, 5);

    $profile->refresh();
    expect((float) $profile->rating_avg)->toBe(5.0);

    // Second review: rating 3
    $order2 = Order::factory()->create([
        'client_id' => User::factory()->client()->create()->id,
        'designer_id' => $designer->id,
        'status' => OrderStatus::Delivered,
        'delivered_at' => now(),
    ]);
    $client2 = User::find($order2->client_id);
    $service->submitReview($order2, $client2, 3);

    $profile->refresh();
    expect((float) $profile->rating_avg)->toBe(4.0); // (5+3)/2
});

it('recalculates designer total_reviews after submission', function () {
    Event::fake([ReviewSubmitted::class]);

    $designer = User::factory()->designer()->create();
    $profile = DesignerProfile::factory()->create(['user_id' => $designer->id]);

    $order = Order::factory()->create([
        'client_id' => User::factory()->client()->create()->id,
        'designer_id' => $designer->id,
        'status' => OrderStatus::Delivered,
        'delivered_at' => now(),
    ]);

    $service = app(ReviewService::class);
    $service->submitReview($order, User::find($order->client_id), 4);

    $profile->refresh();
    expect($profile->total_reviews)->toBe(1);
});

// ── Designer Response ──────────────────────────────────────

it('allows designer to respond to review', function () {
    $designer = User::factory()->designer()->create();
    $review = Review::factory()->create(['designer_id' => $designer->id]);

    $service = app(ReviewService::class);
    $updated = $service->respondToReview($review, $designer, 'Thank you for the feedback!');

    expect($updated->designer_response)->toBe('Thank you for the feedback!')
        ->and($updated->designer_responded_at)->not->toBeNull();
});

it('prevents non-designer from responding', function () {
    $designer = User::factory()->designer()->create();
    $other = User::factory()->designer()->create();
    $review = Review::factory()->create(['designer_id' => $designer->id]);

    $service = app(ReviewService::class);
    $service->respondToReview($review, $other, 'I will respond.');
})->throws(ValidationException::class, 'Only the reviewed designer can respond.');

it('prevents duplicate designer response', function () {
    $designer = User::factory()->designer()->create();
    $review = Review::factory()->withDesignerResponse()->create(['designer_id' => $designer->id]);

    $service = app(ReviewService::class);
    $service->respondToReview($review, $designer, 'Another response.');
})->throws(ValidationException::class, 'A response has already been submitted for this review.');

it('validates response not empty', function () {
    $designer = User::factory()->designer()->create();
    $review = Review::factory()->create(['designer_id' => $designer->id]);

    $service = app(ReviewService::class);
    $service->respondToReview($review, $designer, '   ');
})->throws(ValidationException::class, 'Response cannot be empty.');

it('validates response max 500 characters', function () {
    $designer = User::factory()->designer()->create();
    $review = Review::factory()->create(['designer_id' => $designer->id]);

    $service = app(ReviewService::class);
    $service->respondToReview($review, $designer, str_repeat('a', 501));
})->throws(ValidationException::class, 'Response must not exceed 500 characters.');

// ── Rating Breakdown ──────────────────────────────────────

it('calculates rating breakdown correctly', function () {
    $designer = User::factory()->designer()->create();

    Review::factory()->count(3)->create(['designer_id' => $designer->id, 'rating' => 5]);
    Review::factory()->count(2)->create(['designer_id' => $designer->id, 'rating' => 4]);
    Review::factory()->count(1)->create(['designer_id' => $designer->id, 'rating' => 2]);

    $service = app(ReviewService::class);
    $breakdown = $service->getRatingBreakdown($designer->id);

    expect($breakdown)->toBe([5 => 3, 4 => 2, 3 => 0, 2 => 1, 1 => 0]);
});

// ── Event Dispatch ──────────────────────────────────────

it('dispatches ReviewSubmitted event', function () {
    Event::fake([ReviewSubmitted::class]);

    $client = User::factory()->client()->create();
    $order = createDeliveredOrder(client: $client);

    $service = app(ReviewService::class);
    $service->submitReview($order, $client, 5, 'Amazing!');

    Event::assertDispatched(ReviewSubmitted::class, function (ReviewSubmitted $event) use ($client) {
        return $event->review->reviewer_id === $client->id;
    });
});
