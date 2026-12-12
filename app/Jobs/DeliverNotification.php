<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\Notification;
use App\Services\Notification\NotificationService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Sends a notification's push, SMS and email once the user's quiet hours
 * end. The in-app record and badge update already happened when it was
 * created. If quiet hours were changed meanwhile, it waits again.
 */
final class DeliverNotification implements ShouldQueue
{
    use Queueable;

    public function __construct(public readonly string $notificationId) {}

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
