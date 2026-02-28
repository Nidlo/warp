<?php

declare(strict_types=1);

namespace App\GraphQL\Queries;

use App\Services\Review\ReviewService;

final readonly class RatingBreakdown
{
    public function __construct(
        private ReviewService $reviewService,
    ) {}

    /**
     * @param  array{designerId: string}  $args
     * @return array{five: int, four: int, three: int, two: int, one: int}
     */
    public function __invoke(mixed $root, array $args): array
    {
        $breakdown = $this->reviewService->getRatingBreakdown($args['designerId']);

        return [
            'five' => $breakdown[5],
            'four' => $breakdown[4],
            'three' => $breakdown[3],
            'two' => $breakdown[2],
            'one' => $breakdown[1],
        ];
    }
}
