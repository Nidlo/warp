<?php

declare(strict_types=1);

namespace App\Services\Notification;

use App\Enums\DeliveryStatus;
use App\Enums\NotificationCategory;
use App\Enums\NotificationType;
use App\Events\NotificationCreated;
use App\Jobs\DeliverNotification;
use App\Models\DeliveryLog;
use App\Models\Notification;
use App\Models\User;
use App\Services\Messaging\Channels\ChannelRegistry;
use App\Services\Messaging\Channels\OutboundMessage;
use App\Services\Messaging\DeepLink;
use Illuminate\Support\Facades\Log;

class NotificationService
{
    /** Categories that may reach a user on a channel they did not pick when every picked one failed. */
    private const FALLBACK_CATEGORIES = [NotificationCategory::Orders, NotificationCategory::Payments];

    public function __construct(private readonly ChannelRegistry $channels) {}

    /**
     * Create a notification and queue its delivery.
     *
     * The in-app record and badge update happen now. Every other channel is
     * sent by a job on the messaging queue once the surrounding transaction
     * commits, held until quiet hours end.
     */
    public function send(
        User $user,
        NotificationType $type,
        string $title,
        string $body,
        array $data = [],
        ?string $actionUrl = null,
    ): Notification {
        /** @var Notification $notification */
        $notification = $user->notifications()->create([
            'type' => $type,
            'title' => $title,
            'body' => $body,
            'data' => ! empty($data) ? $data : null,
            'action_url' => DeepLink::safePath($actionUrl),
        ]);

        try {
            event(new NotificationCreated($notification));
        } catch (\Throwable $e) {
            Log::warning('Failed to broadcast notification', [
                'notification_id' => $notification->id,
                'error' => $e->getMessage(),
            ]);
        }

        $delivery = DeliverNotification::dispatch($notification->id);
        if ($user->isInQuietHours()) {
            $delivery->delay($user->quietHoursEnd());
        }

        return $notification;
    }

    /**
     * Send a stored notification on every channel the user picked for its
     * category, reading the preferences at send time. A channel already
     * logged as sent is never sent again. When no picked channel succeeds,
     * order and payment news walks the fallback order, skipping channels the
     * user turned off.
     */
    public function deliver(User $user, Notification $notification): void
    {
        $category = $notification->type->category();
        $message = OutboundMessage::fromNotification($notification);
        $tried = [];
        $delivered = false;

        foreach (array_keys($this->channels->all()) as $key) {
            if ($key === 'in_app' || ! $user->wantsChannel($category, $key)) {
                continue;
            }

            $outcome = $this->attempt($user, $notification, $message, $key);
            if ($outcome !== null) {
                $tried[] = $key;
                $delivered = $delivered || $outcome;
            }
        }

        if ($delivered || ! in_array($category, self::FALLBACK_CATEGORIES, true)) {
            return;
        }

        foreach ((array) config('messaging.fallback_order') as $key) {
            if (in_array($key, $tried, true) || $this->refused($user, $category, $key)) {
                continue;
            }

            if ($this->attempt($user, $notification, $message, $key) === true) {
                return;
            }
        }
    }

    /**
     * Sends on one channel and logs the outcome. Null when the channel can't
     * reach this user, so it doesn't count as tried.
     */
    private function attempt(User $user, Notification $notification, OutboundMessage $message, string $key): ?bool
    {
        $channel = $this->channels->get($key);
        if ($channel === null || ! $channel->isAvailableFor($user) || ($key === 'sms' && ! $this->isDormant($user))) {
            return null;
        }

        $log = DeliveryLog::query()->where('notification_id', $notification->id)->where('channel', $key)->first();
        if ($log !== null && $log->status !== DeliveryStatus::Failed && $log->status !== DeliveryStatus::Queued) {
            return true;
        }

        $result = $channel->send($user, $message);

        DeliveryLog::query()->updateOrCreate(
            ['notification_id' => $notification->id, 'channel' => $key],
            [
                'user_id' => $user->id,
                'category' => $notification->type->category()->value,
                'status' => $result->ok ? DeliveryStatus::Sent : DeliveryStatus::Failed,
                'provider_message_id' => $result->providerMessageId,
                'cost_estimate_minor' => $result->costMinor,
                'error_code' => $result->errorCode,
            ],
        );

        return $result->ok;
    }

    private function refused(User $user, NotificationCategory $category, string $key): bool
    {
        return ($user->notification_preferences[$category->value][$key] ?? null) === false;
    }

    /**
     * Build the SMS body with the deep-link URL appended. The URL line is
     * built first and reserved so truncation of {title}: {body} for the
     * 160-char window can never sever the link, otherwise the SMS would
     * look broken in clients that auto-detect bare URLs (most mobile OSes).
     *
     * The optional stop link (a short route to the notification settings)
     * is reserved the same way.
     *
     * Public + static so tests can pin the truncation/URL-preserves invariants
     * without dragging in the SmsService dependency graph.
     */
    public static function composeSmsMessage(string $title, string $body, ?string $absoluteActionUrl, ?string $stopUrl = null): string
    {
        $prefix = 'Nidlo: ';
        $urlSuffix = ($absoluteActionUrl !== null ? " View: {$absoluteActionUrl}" : '')
            .($stopUrl !== null ? " Stop: {$stopUrl}" : '');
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

    private function isDormant(User $user): bool
    {
        if ($user->last_active_at === null) {
            return true;
        }

        return $user->last_active_at->lt(now()->subMinutes(30));
    }
}
