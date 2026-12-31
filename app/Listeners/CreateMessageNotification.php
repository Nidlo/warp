<?php

declare(strict_types=1);

namespace App\Listeners;

use App\Enums\NotificationType;
use App\Events\MessageSent;
use App\Models\Message;
use App\Models\Notification;
use App\Models\User;
use App\Services\Notification\NotificationService;

class CreateMessageNotification
{
    public function __construct(
        private readonly NotificationService $notificationService,
    ) {}

    public function handle(MessageSent $event): void
    {
        foreach ($event->recipientIds as $recipientId) {
            $this->notify($event->message, $recipientId);
        }
    }

    private function notify(Message $message, string $recipientId): void
    {
        $recipient = User::find($recipientId);
        if ($recipient === null) {
            return;
        }

        // Throttle: skip if we sent a message_received notification for the same
        // conversation in the last 60 seconds to avoid spamming during rapid chats.
        $recentExists = Notification::where('user_id', $recipientId)
            ->where('type', NotificationType::MessageReceived)
            ->where('created_at', '>', now()->subSeconds(60))
            ->whereJsonContains('data->conversation_id', $message->conversation_id)
            ->exists();

        if ($recentExists) {
            return;
        }

        $message->loadMissing('sender');
        $senderName = $message->sender?->full_name ?? 'Someone';
        $preview = $message->body
            ? mb_substr($message->body, 0, 80)
            : 'Sent a media attachment';

        $this->notificationService->send(
            user: $recipient,
            type: NotificationType::MessageReceived,
            title: "New message from {$senderName}",
            body: $preview,
            data: [
                'conversation_id' => $message->conversation_id,
                'message_id' => $message->id,
                'sender_id' => $message->sender_id,
            ],
            actionUrl: "/messages/{$message->conversation_id}",
        );
    }
}
