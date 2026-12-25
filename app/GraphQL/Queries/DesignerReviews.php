<?php

declare(strict_types=1);

namespace App\GraphQL\Queries;

use App\Models\Review;

final readonly class DesignerReviews
{
    /**
     * @param  array{designerId: string, first?: int, page?: int}  $args
     * @return array{data: \Illuminate\Support\Collection, paginatorInfo: array{count: int, hasMorePages: bool, endCursor: ?string}}
     */
    public function __invoke(mixed $root, array $args): array
    {
        $first = $args['first'] ?? 10;
        $page = $args['page'] ?? 1;
        $offset = ($page - 1) * $first;

        // Hide reports + admin-actioned rows from the public listing.
        // (BE-NIDLO-REVIEW-07)
        $reviews = Review::where('designer_id', $args['designerId'])
            ->visible()
            ->personal()
            ->with('reviewer')
            ->orderBy('created_at', 'desc')
            ->skip($offset)
            ->take($first + 1)
            ->get();

        $hasMore = $reviews->count() > $first;

        if ($hasMore) {
            $reviews = $reviews->take($first);
        }

        $lastItem = $reviews->last();

        return [
            'data' => $reviews,
            'paginatorInfo' => [
                'count' => $reviews->count(),
                'hasMorePages' => $hasMore,
                'endCursor' => $lastItem ? base64_encode($lastItem->id) : null,
            ],
        ];
    }
}
