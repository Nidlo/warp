<?php

declare(strict_types=1);

namespace App\GraphQL\Mutations;

use App\Models\Conversation;
use App\Models\Order;
use App\Models\User;
use App\Services\Messaging\MessageService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

final readonly class StartTeamConversation
{
    public function __construct(
        private MessageService $messageService,
    ) {}

    /**
     * @param  array{orderId: string}  $args
     */
    public function __invoke(mixed $root, array $args): Conversation
    {
        /** @var User $user */
        $user = Auth::user();
        $order = Order::find($args['orderId']);

        if ($order === null) {
            throw ValidationException::withMessages([
                'orderId' => ['Order not found.'],
            ]);
        }

        return $this->messageService->getOrCreateTeamConversation($order, $user);
    }
}
