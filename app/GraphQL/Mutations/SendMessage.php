<?php

declare(strict_types=1);

namespace App\GraphQL\Mutations;

use App\Models\Message;
use App\Models\User;
use App\Services\Messaging\MessageService;
use Illuminate\Support\Facades\Auth;

final readonly class SendMessage
{
    public function __construct(
        private MessageService $messageService,
    ) {}

    /**
     * @param  array{input: array<string, mixed>}  $args
     */
    public function __invoke(mixed $root, array $args): Message
    {
        /** @var User $user */
        $user = Auth::user();

        return $this->messageService->sendMessage($user, $args['input']);
    }
}
