<?php

declare(strict_types=1);

namespace App\Services\Messaging\Channels;

use App\Models\User;
use App\Services\Notification\NotificationService;
use App\Services\Sms\SmsService;
use Illuminate\Support\Facades\Log;
use Throwable;

final class SmsChannel implements MessagingChannel
{
    public function __construct(private readonly SmsService $sms) {}

    public function key(): string
    {
        return 'sms';
    }

    public function isAvailableFor(User $user): bool
    {
        return $user->phone !== null;
    }

    public function send(User $user, OutboundMessage $message): DeliveryResult
    {
        try {
            $ok = $this->sms->send(
                (string) $user->phone,
                NotificationService::composeSmsMessage(
                    $message->title,
                    $message->body,
                    $message->linkFor($this->key()),
                    route('notifications.preferences-link'),
                ),
                $message->type->value,
                $user->id,
            );
        } catch (Throwable $e) {
            Log::warning('SMS notification failed', ['user_id' => $user->id, 'error' => $e::class]);

            return DeliveryResult::failed('sms_failed');
        }

        return $ok ? DeliveryResult::sent() : DeliveryResult::failed('sms_failed');
    }
}
