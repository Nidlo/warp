<?php

declare(strict_types=1);

namespace App\Services\Messaging\Channels;

use App\Models\User;
use App\Services\Mail\MailChannel;
use App\Services\Notification\NotificationEmailComposer;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Email links go straight to the screen, not through a deep link: mail
 * scanners open links before the user does, which would mark it read.
 */
final class EmailChannel implements MessagingChannel
{
    public function __construct(
        private readonly MailChannel $mailer,
        private readonly NotificationEmailComposer $composer,
    ) {}

    public function key(): string
    {
        return 'email';
    }

    public function isAvailableFor(User $user): bool
    {
        return $user->email !== null && $this->mailer->isConfigured();
    }

    public function send(User $user, OutboundMessage $message): DeliveryResult
    {
        try {
            $payload = $this->composer->compose($user, $message->type, $message->title, $message->body, $message->data, $message->actionUrl);
            $id = $this->mailer->send(
                toAddress: (string) $user->email,
                subject: $payload['subject'],
                html: $payload['html'],
                unsubscribeUrl: $payload['unsubscribeUrl'],
                category: $message->type->value,
                userId: $user->id,
            );
        } catch (Throwable $e) {
            Log::warning('Email notification failed', ['user_id' => $user->id, 'type' => $message->type->value, 'error' => $e::class]);

            return DeliveryResult::failed('email_failed');
        }

        return $id !== null ? DeliveryResult::sent($id) : DeliveryResult::failed('email_failed');
    }
}
