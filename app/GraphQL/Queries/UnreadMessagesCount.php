<?php

declare(strict_types=1);

namespace App\GraphQL\Queries;

use App\Models\Conversation;
use App\Models\Message;
use App\Models\User;
use Illuminate\Support\Facades\Auth;

final readonly class UnreadMessagesCount
{
    public function __invoke(mixed $root, array $args): int
    {
        /** @var User $user */
        $user = Auth::user();

        $conversationIds = Conversation::query()
            ->forUser($user->id)
            ->pluck('id');

        if ($conversationIds->isEmpty()) {
            return 0;
        }

        return Message::whereIn('conversation_id', $conversationIds)
            ->visible()
            ->forRecipient($user->id)
            ->unread()
            ->count();
    }
}
