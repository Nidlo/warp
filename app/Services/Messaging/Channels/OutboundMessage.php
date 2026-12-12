<?php

declare(strict_types=1);

namespace App\Services\Messaging\Channels;

use App\Enums\NotificationType;
use App\Models\Notification;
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
