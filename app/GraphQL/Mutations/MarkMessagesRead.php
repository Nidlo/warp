<?php

declare(strict_types=1);

namespace App\GraphQL\Mutations;

use App\Models\Conversation;
use App\Models\User;
use App\Services\Messaging\MessageService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

final readonly class MarkMessagesRead
{
    public function __construct(
        private MessageService $messageService,
    ) {}

    /**
     * @param  array{conversationId: string}  $args
     */
    public function __invoke(mixed $root, array $args): bool
    {
        /** @var User $user */
        $user = Auth::user();

        $conversation = Conversation::find($args['conversationId']);
        if ($conversation === null) {
            throw ValidationException::withMessages([
                'conversationId' => ['Conversation not found.'],
            ]);
        }

        $this->messageService->markAsRead($user, $conversation);

        return true;
    }
}
