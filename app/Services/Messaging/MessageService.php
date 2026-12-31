<?php

declare(strict_types=1);

namespace App\Services\Messaging;

use App\Enums\ConversationKind;
use App\Events\MessageSent;
use App\Events\MessagesRead;
use App\Models\Conversation;
use App\Models\ConversationRead;
use App\Models\Message;
use App\Models\Order;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

final readonly class MessageService
{
    public const NOT_A_PARTICIPANT = 'You are not a participant in this conversation.';

    public function getOrCreateConversation(Order $order): Conversation
    {
        return Conversation::firstOrCreate(
            ['order_id' => $order->id, 'kind' => ConversationKind::Client],
            [
                'designer_id' => $order->designer_id,
                'client_id' => $order->client_id,
                'last_message_at' => now(),
            ],
        );
    }

    /** The order's team-only thread; the user must be on the order's team. */
    public function getOrCreateTeamConversation(Order $order, User $user): Conversation
    {
        if (! Order::query()->whereKey($order->id)->teamOf($user->id)->exists()) {
            throw ValidationException::withMessages([
                'orderId' => ['You are not a participant in this order.'],
            ]);
        }

        return Conversation::firstOrCreate(
            ['order_id' => $order->id, 'kind' => ConversationKind::Team],
            [
                'designer_id' => $order->designer_id,
                'client_id' => null,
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
                'conversationId' => [self::NOT_A_PARTICIPANT],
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
            event(new MessageSent($message, $conversation->recipientIds($sender->id), $conversation->isTeam()));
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
                'conversationId' => [self::NOT_A_PARTICIPANT],
            ]);
        }

        if ($conversation->isTeam()) {
            $unread = $this->teamUnreadCount($user, [$conversation->id]);
            ConversationRead::updateOrCreate(
                ['conversation_id' => $conversation->id, 'user_id' => $user->id],
                ['last_read_at' => now()],
            );

            return $unread;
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
     * Visible messages from others in these team threads that arrived after
     * the user last read each thread.
     *
     * @param  list<string>  $conversationIds
     */
    public function teamUnreadCount(User $user, array $conversationIds): int
    {
        if ($conversationIds === []) {
            return 0;
        }

        return Message::query()
            ->whereIn('conversation_id', $conversationIds)
            ->visible()
            ->forRecipient($user->id)
            ->whereNotExists(ConversationRead::query()
                ->whereColumn('conversation_reads.conversation_id', 'messages.conversation_id')
                ->where('conversation_reads.user_id', $user->id)
                ->whereColumn('conversation_reads.last_read_at', '>=', 'messages.created_at'))
            ->count();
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
