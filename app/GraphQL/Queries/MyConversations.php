<?php

declare(strict_types=1);

namespace App\GraphQL\Queries;

use App\Models\Conversation;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;

final readonly class MyConversations
{
    /**
     * @return Collection<int, Conversation>
     */
    public function __invoke(mixed $root, array $args): Collection
    {
        /** @var User $user */
        $user = Auth::user();

        return Conversation::query()
            ->forUser($user->id)
            ->with(['order', 'designer', 'client', 'latestMessage'])
            ->orderByDesc('last_message_at')
            ->get();
    }
}
