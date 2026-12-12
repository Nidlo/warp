<?php

declare(strict_types=1);

namespace App\Services\Notification;

use App\Enums\NotificationType;
use App\Events\NotificationCreated;
use App\Jobs\DeliverNotification;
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
     * Push, SMS and email follow the user's preferences and wait for quiet hours to end.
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
        /** @var Notification $notification */
        $notification = $user->notifications()->create([
            'type' => $type,
            'title' => $title,
            'body' => $body,
            'data' => ! empty($data) ? $data : null,
            'action_url' => $actionUrl,
        ]);

        // 2. Realtime badge update. In-app only, so it is not held back by
        // quiet hours.
        try {
            event(new NotificationCreated($notification));
        } catch (\Throwable $e) {
            Log::warning('Failed to broadcast notification', [
                'notification_id' => $notification->id,
                'error' => $e->getMessage(),
            ]);
        }

        // 3. Push, SMS and email wait until quiet hours end instead of
        // being dropped.
        if ($user->isInQuietHours()) {
            DeliverNotification::dispatch($notification->id)->delay($user->quietHoursEnd());

            return $notification;
        }

        $this->deliver($user, $notification);

        return $notification;
    }

    /**
     * Send a stored notification over the user's outside-the-app channels.
     */
    public function deliver(User $user, Notification $notification): void
    {
        $type = $notification->type;
        $title = $notification->title;
        $body = $notification->body;
        $data = $notification->data ?? [];
        $absoluteActionUrl = self::absolutizeUrl($notification->action_url);

        if ($user->wantsChannel($type->category(), 'push') && $user->fcm_token) {
            $this->sendPush($user, $title, $body, $data, $absoluteActionUrl);
        }

        // SMS fallback: only for dormant users (no activity in 30 min).
        if ($user->wantsChannel($type->category(), 'sms') && $this->isDormant($user)) {
            $this->sendSms($user, $type, $title, $body, $absoluteActionUrl);
        }

        // Transactional email via Resend. No dormant-only gate: email carries
        // security alerts and receipts the user expects regardless of recent
        // activity. Skipped when the user has no email on file.
        if ($user->email !== null && $user->wantsChannel($type->category(), 'email')) {
            $this->sendEmail($user, $type, $title, $body, $data, $absoluteActionUrl);
        }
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

    private function sendSms(User $user, NotificationType $type, string $title, string $body, ?string $absoluteActionUrl): void
    {
        if (! $user->phone) {
            return;
        }

        try {
            $this->sms->send(
                $user->phone,
                $this->composeSmsMessage($title, $body, $absoluteActionUrl),
                $type->value,
                $user->id,
            );
        } catch (\Throwable $e) {
            Log::warning('SMS notification failed', [
                'user_id' => $user->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Build the SMS body with the deep-link URL appended. The URL line is
     * built first and reserved so truncation of {title}: {body} for the
     * 160-char window can never sever the link, otherwise the SMS would
     * look broken in clients that auto-detect bare URLs (most mobile OSes).
     *
     * Public + static so tests can pin the truncation/URL-preserves invariants
     * without dragging in the SmsService dependency graph.
     */
    public static function composeSmsMessage(string $title, string $body, ?string $absoluteActionUrl): string
    {
        $prefix = 'Nidlo: ';
        $urlSuffix = $absoluteActionUrl !== null ? " View: {$absoluteActionUrl}" : '';
        $textBudget = 160 - mb_strlen($prefix) - mb_strlen($urlSuffix);

        $text = "{$title}: {$body}";
        if (mb_strlen($text) > $textBudget) {
            $text = $textBudget > 3
                ? mb_substr($text, 0, $textBudget - 3).'...'
                : mb_substr($text, 0, max(0, $textBudget));
        }

        return $prefix.$text.$urlSuffix;
    }

    /**
     * Absolutize an actionUrl. Nulls pass through. Already-absolute URLs
     * (http:// or https://) are kept as-is. Bare paths get the frontend
     * base prepended so SMS/email recipients land on the right host,
     * we never want a relative href in an email or a bare /path string
     * in an SMS body where most OS auto-linkifiers won't match it.
     */
    public static function absolutizeUrl(?string $actionUrl): ?string
    {
        if ($actionUrl === null || $actionUrl === '') {
            return null;
        }

        if (str_starts_with($actionUrl, 'http://') || str_starts_with($actionUrl, 'https://')) {
            return $actionUrl;
        }

        $base = rtrim((string) (config('app.frontend_url') ?: config('app.url')), '/');
        $path = '/'.ltrim($actionUrl, '/');

        return $base.$path;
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
                category: $type->value,
                userId: $user->id,
            );
        } catch (\Throwable $e) {
            // Email is fire-and-forget. A Resend hiccup must not roll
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
