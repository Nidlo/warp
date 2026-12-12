<?php

declare(strict_types=1);

namespace App\Services\Messaging\Channels;

use App\Enums\NotificationType;
use App\Models\Notification;
use App\Services\Messaging\DeepLink;
use App\Services\Notification\NotificationService;

/**
 * What every channel sends for one notification.
 */
final readonly class OutboundMessage
{
    /**
     * @param  array<string, mixed>  $data
     */
    public function __construct(
        public NotificationType $type,
        public string $title,
        public string $body,
        public array $data = [],
        public ?string $actionUrl = null,
        public ?string $notificationId = null,
    ) {}

    /**
     * The link to put in a message on this channel: a signed deep link that
     * marks the notification read, or the plain screen link when there is
     * no stored notification behind it.
     */
    public function linkFor(string $channel): ?string
    {
        if ($this->actionUrl === null || $this->notificationId === null) {
            return $this->actionUrl;
        }

        return DeepLink::for($this->notificationId, $channel);
    }

    public static function fromNotification(Notification $notification): self
    {
        return new self(
            type: $notification->type,
            title: $notification->title,
            body: $notification->body,
            data: $notification->data ?? [],
            actionUrl: NotificationService::absolutizeUrl($notification->action_url),
            notificationId: $notification->id,
        );
    }
}
