<?php

declare(strict_types=1);

namespace App\Services\Messaging\Channels;

use App\Models\User;
use App\Services\Notification\FcmService;

final class PushChannel implements MessagingChannel
{
    public function __construct(private readonly FcmService $fcm) {}

    public function key(): string
    {
        return 'push';
    }

    public function isAvailableFor(User $user): bool
    {
        return $user->fcm_token !== null && $this->fcm->isConfigured();
    }

    public function send(User $user, OutboundMessage $message): DeliveryResult
    {
        $data = $message->data;
        $link = $message->linkFor($this->key());
        if ($link !== null) {
            $data['click_action'] = $link;
        }

        return $this->fcm->send((string) $user->fcm_token, $message->title, $message->body, $data)
            ? DeliveryResult::sent()
            : DeliveryResult::failed('push_failed');
    }
}
