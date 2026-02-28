<?php

declare(strict_types=1);

namespace App\Services\Messaging;

use App\Events\MessageSent;
use App\Events\MessagesRead;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\Order;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

final readonly class MessageService
{
    public function getOrCreateConversation(Order $order): Conversation
    {
        return Conversation::firstOrCreate(
            ['order_id' => $order->id],
            [
                'designer_id' => $order->designer_id,
                'client_id' => $order->client_id,
                'last_message_at' => now(),
            ],
        );
    }

    /**
     * @param  array<string, mixed>  $input
     */
    public function sendMessage(User $sender, array $input): Message
    {
        $body = $input['body'] ?? null;
        $mediaUrl = $input['mediaUrl'] ?? null;

        if ($body === null && $mediaUrl === null) {
            throw ValidationException::withMessages([
                'body' => ['Message must have text content or a media attachment.'],
            ]);
        }

        $conversation = $this->resolveConversation($sender, $input);

        if (! $conversation->isParticipant($sender)) {
            throw ValidationException::withMessages([
                'conversationId' => ['You are not a participant in this conversation.'],
            ]);
        }

        $message = DB::transaction(function () use ($conversation, $sender, $body, $mediaUrl) {
            $message = Message::create([
                'conversation_id' => $conversation->id,
                'sender_id' => $sender->id,
                'body' => $body,
                'media_url' => $mediaUrl,
                'media_type' => $mediaUrl !== null ? 'image' : null,
            ]);

            $conversation->update(['last_message_at' => $message->created_at]);

            return $message;
        });

        try {
            $recipientId = $conversation->recipientId($sender->id);
            event(new MessageSent($message, $recipientId));
        } catch (\Throwable $e) {
            Log::warning('Failed to broadcast MessageSent event', [
                'message_id' => $message->id,
                'error' => $e->getMessage(),
            ]);
        }

        return $message->load('sender');
    }

    public function markAsRead(User $user, Conversation $conversation): int
    {
        if (! $conversation->isParticipant($user)) {
            throw ValidationException::withMessages([
                'conversationId' => ['You are not a participant in this conversation.'],
            ]);
        }

        $count = $conversation->messages()
            ->forRecipient($user->id)
            ->unread()
            ->update(['read_at' => now()]);

        if ($count > 0) {
            try {
                event(new MessagesRead(
                    conversationId: $conversation->id,
                    readBy: $user->id,
                    readAt: now()->toISOString(),
                ));
            } catch (\Throwable $e) {
                Log::warning('Failed to broadcast MessagesRead event', [
                    'conversation_id' => $conversation->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return $count;
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private function resolveConversation(User $sender, array $input): Conversation
    {
        if (isset($input['conversationId'])) {
            $conversation = Conversation::find($input['conversationId']);
            if ($conversation === null) {
                throw ValidationException::withMessages([
                    'conversationId' => ['Conversation not found.'],
                ]);
            }

            return $conversation;
        }

        if (isset($input['orderId'])) {
            $order = Order::find($input['orderId']);
            if ($order === null) {
                throw ValidationException::withMessages([
                    'orderId' => ['Order not found.'],
                ]);
            }

            if ($order->designer_id !== $sender->id && $order->client_id !== $sender->id) {
                throw ValidationException::withMessages([
                    'orderId' => ['You are not a participant in this order.'],
                ]);
            }

            if ($order->client_id === null) {
                throw ValidationException::withMessages([
                    'orderId' => ['Cannot start a conversation on an order without a linked client.'],
                ]);
            }

            return $this->getOrCreateConversation($order);
        }

        throw ValidationException::withMessages([
            'conversationId' => ['Either conversationId or orderId must be provided.'],
        ]);
    }
}
