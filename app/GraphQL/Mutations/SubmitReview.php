<?php

declare(strict_types=1);

namespace App\GraphQL\Mutations;

use App\Models\Order;
use App\Models\Review;
use App\Services\Media\MediaValidator;
use App\Services\Review\ReviewService;

final readonly class SubmitReview
{
    public function __construct(
        private ReviewService $reviewService,
        private MediaValidator $validator,
    ) {}

    /**
     * @param  array{input: array{orderId: string, rating: int, comment: ?string, photos: ?array}}  $args
     */
    public function __invoke(mixed $root, array $args): Review
    {
        $input = $args['input'];
        $order = Order::findOrFail($input['orderId']);
        $reviewer = auth()->user();

        // Mime-sniff each review photo so a hostile JPEG-extension upload
        // can't reach storage.
        foreach ($input['photos'] ?? [] as $i => $photo) {
            $this->validator->validateImage($photo, "photos.{$i}");
        }

        return $this->reviewService->submitReview(
            order: $order,
            reviewer: $reviewer,
            rating: (int) $input['rating'],
            comment: $input['comment'] ?? null,
            photoFiles: $input['photos'] ?? null,
        );
    }
}
