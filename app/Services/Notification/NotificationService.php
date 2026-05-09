<?php

declare(strict_types=1);

namespace App\Services\Notification;

use App\Enums\NotificationType;
use App\Events\NotificationCreated;
use App\Jobs\SendPushNotification;
use App\Models\Notification;
use App\Models\User;
use App\Services\Sms\SmsService;
use Illuminate\Support\Facades\Log;

class NotificationService
{
    public function __construct(
        private readonly SmsService $sms,
        private readonly ResendMailer $mailer,
        private readonly NotificationEmailComposer $emailComposer,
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

        // 4b. Transactional email via Resend. No dormant-only gate here —
        // email is the operationally important channel (security alerts,
        // payment receipts) that the user expects regardless of recent
        // activity. Skipped silently when the user has no email on file.
        if ($user->email !== null && $user->wantsChannel($type, 'email')) {
            $this->sendEmail($user, $type, $title, $body, $data, $actionUrl);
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

    /**
     * Dispatch FCM delivery to a queue so a slow FCM API call doesn't
     * block the GraphQL request that created the notification.
     */
    private function sendPush(User $user, string $title, string $body, array $data, ?string $actionUrl): void
    {
        $token = $user->fcm_token;
        if ($token === null) {
            return;
        }

        $pushData = $data;
        if ($actionUrl !== null) {
            $pushData['click_action'] = $actionUrl;
        }

        SendPushNotification::dispatch($token, $title, $body, $pushData);
    }

    private function sendSms(User $user, string $title, string $body): void
    {
        if (! $user->phone) {
            return;
        }

        try {
            $message = "Nidlo: {$title} — {$body}";
            // Truncate to SMS-friendly length
            if (mb_strlen($message) > 160) {
                $message = mb_substr($message, 0, 157).'...';
            }

            $this->sms->send($user->phone, $message);
        } catch (\Throwable $e) {
            Log::warning('SMS notification failed', [
                'user_id' => $user->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function sendEmail(
        User $user,
        NotificationType $type,
        string $title,
        string $body,
        array $data,
        ?string $actionUrl,
    ): void {
        try {
            $payload = $this->emailComposer->compose($user, $type, $title, $body, $data, $actionUrl);
            $this->mailer->send(
                toAddress: (string) $user->email,
                subject: $payload['subject'],
                html: $payload['html'],
                unsubscribeUrl: $payload['unsubscribeUrl'],
            );
        } catch (\Throwable $e) {
            // Email is fire-and-forget — a Resend hiccup must not roll
            // back the in-app notification row. Swallow + log.
            Log::warning('Email notification failed', [
                'user_id' => $user->id,
                'type' => $type->value,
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
