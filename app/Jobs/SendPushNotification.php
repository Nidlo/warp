<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Services\Notification\FcmService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Async wrapper around FcmService::send so a slow FCM API call never
 * blocks the GraphQL request that created the notification. The
 * notification is already persisted + broadcast by NotificationService;
 * this job is purely the push-delivery side-channel.
 *
 * FcmService handles invalid-token cleanup internally and never throws,
 * so we deliberately do not retry - a returned `false` is already the
 * terminal state.
 */
final class SendPushNotification implements ShouldQueue
{
    use Queueable;

    /**
     * @param  array<string, string|int|bool>  $data
     */
    public function __construct(
        public readonly string $fcmToken,
        public readonly string $title,
        public readonly string $body,
        public readonly array $data = [],
    ) {}

    public function handle(FcmService $fcm): void
    {
        $fcm->send($this->fcmToken, $this->title, $this->body, $this->data);
    }
}
