<?php

declare(strict_types=1);

namespace App\GraphQL\Types;

use App\Models\Conversation;
use App\Models\User;
use Illuminate\Support\Facades\Auth;

final readonly class ConversationUnreadCount
{
    public function __invoke(Conversation $conversation): int
    {
        /** @var User $user */
        $user = Auth::user();

        return $conversation->messages()
            ->visible()
            ->forRecipient($user->id)
            ->unread()
            ->count();
    }
}
