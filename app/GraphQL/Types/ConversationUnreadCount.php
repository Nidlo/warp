<?php

declare(strict_types=1);

namespace App\GraphQL\Types;

use App\Models\Conversation;
use App\Models\User;
use App\Services\Messaging\MessageService;
use Illuminate\Support\Facades\Auth;

final readonly class ConversationUnreadCount
{
    public function __construct(
        private MessageService $messageService,
    ) {}

    public function __invoke(Conversation $conversation): int
    {
        /** @var User $user */
        $user = Auth::user();

        if ($conversation->isTeam()) {
            return $this->messageService->teamUnreadCount($user, [$conversation->id]);
        }

        return $conversation->messages()
            ->visible()
            ->forRecipient($user->id)
            ->unread()
            ->count();
    }
}
