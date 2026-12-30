<?php

declare(strict_types=1);

namespace App\GraphQL\Queries;

use App\Enums\ConversationKind;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\User;
use App\Services\Messaging\MessageService;
use Illuminate\Support\Facades\Auth;

final readonly class UnreadMessagesCount
{
    public function __construct(
        private MessageService $messageService,
    ) {}

    public function __invoke(mixed $root, array $args): int
    {
        /** @var User $user */
        $user = Auth::user();

        $conversations = Conversation::query()
            ->forUser($user->id)
            ->get(['id', 'kind']);

        if ($conversations->isEmpty()) {
            return 0;
        }

        [$team, $client] = $conversations->partition(fn (Conversation $c) => $c->kind === ConversationKind::Team);

        $clientUnread = $client->isEmpty() ? 0 : Message::whereIn('conversation_id', $client->pluck('id'))
            ->visible()
            ->forRecipient($user->id)
            ->unread()
            ->count();

        return $clientUnread + $this->messageService->teamUnreadCount($user, $team->pluck('id')->values()->all());
    }
}
