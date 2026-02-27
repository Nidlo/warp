<?php

declare(strict_types=1);

namespace App\GraphQL\Mutations;

use App\Models\Order;
use App\Services\Messaging\MessageService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

final readonly class StartConversation
{
    public function __construct(
        private MessageService $messageService,
    ) {}

    /**
     * @param  array<string, mixed>  $args
     */
    public function __invoke(mixed $root, array $args): \App\Models\Conversation
    {
        $user = Auth::user();
        $order = Order::find($args['orderId']);

        if ($order === null) {
            throw ValidationException::withMessages([
                'orderId' => ['Order not found.'],
            ]);
        }

        if ($order->designer_id !== $user->id && $order->client_id !== $user->id) {
            throw ValidationException::withMessages([
                'orderId' => ['You are not a participant in this order.'],
            ]);
        }

        if ($order->client_id === null) {
            throw ValidationException::withMessages([
                'orderId' => ['Cannot start a conversation on an order without a linked client.'],
            ]);
        }

        return $this->messageService->getOrCreateConversation($order);
    }
}
