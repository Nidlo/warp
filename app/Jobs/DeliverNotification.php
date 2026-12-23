<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\Notification;
use App\Services\Notification\NotificationService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Sends a notification on every channel outside the app, on the messaging
 * queue, once the transaction that created it has committed. The in-app
 * record and badge update already happened. If quiet hours started
 * meanwhile, it waits again. Safe to retry: channels already sent are
 * skipped.
 */
final class DeliverNotification implements ShouldQueue
{
    use Queueable;

    public function __construct(public readonly string $notificationId)
    {
        $this->onQueue('messaging');
        $this->afterCommit();
    }

    public function handle(NotificationService $notifications): void
    {
        $notification = Notification::query()->with('user')->find($this->notificationId);
        /** @var \App\Models\User|null $user */
        $user = $notification?->user;

        if ($notification === null || $user === null) {
            return;
        }

        if ($user->isInQuietHours()) {
            self::dispatch($notification->id)->delay($user->quietHoursEnd());

            return;
        }

        $notifications->deliver($user, $notification);
    }
}
