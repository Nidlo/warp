<?php

declare(strict_types=1);

namespace App\GraphQL\Queries;

use App\Models\User;
use Illuminate\Support\Facades\Auth;

final readonly class MyNotifications
{
    /**
     * @param  array{first?: int, page?: int}  $args
     */
    public function __invoke(mixed $root, array $args): array
    {
        /** @var User $user */
        $user = Auth::user();

        $first = $args['first'] ?? 20;
        $page = $args['page'] ?? 1;

        $paginated = $user->notifications()
            ->orderByDesc('created_at')
            ->paginate(perPage: $first, page: $page);

        $lastItem = $paginated->lastItem();

        return [
            'data' => $paginated->items(),
            'paginatorInfo' => [
                'count' => $paginated->count(),
                'hasMorePages' => $paginated->hasMorePages(),
                'endCursor' => $lastItem !== null ? (string) $lastItem : null,
            ],
        ];
    }
}
