<?php

declare(strict_types=1);

namespace App\GraphQL\Queries;

use App\Models\User;
use App\Services\Review\PendingReviewService;
use Illuminate\Support\Facades\Auth;

final readonly class PendingReviews
{
    public function __construct(
        private PendingReviewService $service,
    ) {}

    /**
     * Delivered orders the authenticated client still owes a review on.
     *
     * Hard-scoped to the authenticated user via the service - never
     * accepts a userId argument, so no client can enumerate someone
     * else's queue. Returns an empty array for designers (designer
     * accounts can never be the reviewer of one of their own orders).
     *
     * @param  array<string, mixed>  $args
     * @return array<int, \App\Models\Order>
     */
    public function __invoke(mixed $root, array $args): array
    {
        /** @var User|null $user */
        $user = Auth::user();
        if ($user === null) {
            return [];
        }

        return $this->service->forUser($user)->all();
    }
}
