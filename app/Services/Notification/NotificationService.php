<?php

declare(strict_types=1);

namespace App\Services\Notification;

use App\Enums\NotificationType;
use App\Events\NotificationCreated;
use App\Models\Notification;
use App\Models\User;
use App\Services\Sms\SmsService;
use Illuminate\Support\Facades\Log;

class NotificationService
{
    public function __construct(
        private readonly FcmService $fcm,
        private readonly SmsService $sms,
    ) {}

    /**
     * Create and dispatch a notification to a user.
     *
     * Always creates a DB record (for in-app feed).
     * Conditionally sends push (FCM) and SMS based on user preferences and quiet hours.
     */
    public function send(
        User $user,
        NotificationType $type,
        string $title,
        string $body,
        array $data = [],
        ?string $actionUrl = null,
    ): Notification {
        // 1. Always persist to DB (feeds the in-app notification feed)
        $notification = $user->notifications()->create([
            'type' => $type,
            'title' => $title,
            'body' => $body,
            'data' => ! empty($data) ? $data : null,
            'action_url' => $actionUrl,
        ]);

        // 2. Check quiet hours — skip push/SMS delivery, DB record still exists
        if ($user->isInQuietHours()) {
            Log::debug('Notification queued (quiet hours)', [
                'user_id' => $user->id,
                'type' => $type->value,
            ]);

            return $notification;
        }

        // 3. Push notification via FCM
        if ($user->wantsChannel($type, 'push') && $user->fcm_token) {
            $this->sendPush($user, $title, $body, $data, $actionUrl);
        }

        // 4. SMS fallback — only for dormant users (no activity in 30 min)
        if ($user->wantsChannel($type, 'sms') && $this->isDormant($user)) {
            $this->sendSms($user, $title, $body);
        }

        // 5. Broadcast for real-time badge update
        try {
            event(new NotificationCreated($notification));
        } catch (\Throwable $e) {
            Log::warning('Failed to broadcast notification', [
                'notification_id' => $notification->id,
                'error' => $e->getMessage(),
            ]);
        }

        return $notification;
    }

    private function sendPush(User $user, string $title, string $body, array $data, ?string $actionUrl): void
    {
        try {
            $pushData = $data;
            if ($actionUrl) {
                $pushData['click_action'] = $actionUrl;
            }

            $this->fcm->send($user->fcm_token, $title, $body, $pushData);
        } catch (\Throwable $e) {
            Log::warning('FCM push failed', [
                'user_id' => $user->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    private function sendSms(User $user, string $title, string $body): void
    {
        if (! $user->phone) {
            return;
        }

        try {
            $message = "StitchHub: {$title} — {$body}";
            // Truncate to SMS-friendly length
            if (mb_strlen($message) > 160) {
                $message = mb_substr($message, 0, 157) . '...';
            }

            $this->sms->send($user->phone, $message);
        } catch (\Throwable $e) {
            Log::warning('SMS notification failed', [
                'user_id' => $user->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    private function isDormant(User $user): bool
    {
        if ($user->last_active_at === null) {
            return true;
        }

        return $user->last_active_at->lt(now()->subMinutes(30));
    }
}
