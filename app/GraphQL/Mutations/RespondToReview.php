<?php

declare(strict_types=1);

namespace App\GraphQL\Mutations;

use App\Models\Review;
use App\Services\Review\ReviewService;

final readonly class RespondToReview
{
    public function __construct(
        private ReviewService $reviewService,
    ) {}

    /**
     * @param  array{reviewId: string, response: string}  $args
     */
    public function __invoke(mixed $root, array $args): Review
    {
        $review = Review::findOrFail($args['reviewId']);
        $designer = auth()->user();

        return $this->reviewService->respondToReview(
            review: $review,
            designer: $designer,
            response: $args['response'],
        );
    }
}
