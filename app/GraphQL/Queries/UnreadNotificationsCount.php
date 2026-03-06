<?php

declare(strict_types=1);

namespace App\GraphQL\Queries;

use App\Models\User;
use Illuminate\Support\Facades\Auth;

final readonly class UnreadNotificationsCount
{
    public function __invoke(mixed $root, array $args): int
    {
        /** @var User $user */
        $user = Auth::user();

        return $user->unreadNotificationsCount();
    }
}
