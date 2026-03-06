<?php

declare(strict_types=1);

namespace App\GraphQL\Mutations;

use App\Models\User;
use Illuminate\Support\Facades\Auth;

final readonly class MarkAllNotificationsRead
{
    public function __invoke(mixed $root, array $args): bool
    {
        /** @var User $user */
        $user = Auth::user();

        $user->notifications()
            ->whereNull('read_at')
            ->update(['read_at' => now()]);

        return true;
    }
}
