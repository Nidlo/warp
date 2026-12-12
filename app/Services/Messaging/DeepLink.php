<?php

declare(strict_types=1);

namespace App\Services\Messaging;

use App\Models\Notification;

/**
 * Short signed links from a message on any channel back to the exact screen
 * in the app. The signature binds the notification and the channel, so a
 * link can't be pointed at another notification or credited to another
 * channel.
 */
final class DeepLink
{
    public static function for(string $notificationId, string $channel): string
    {
        return rtrim((string) config('app.url'), '/').'/n/'.self::suffix($notificationId, $channel);
    }

    /**
     * The part of the link after `/n/`, for WhatsApp templates whose URL
     * button is approved with that base.
     */
    public static function suffix(string $notificationId, string $channel): string
    {
        return $notificationId.'?c='.rawurlencode($channel).'&s='.self::signature($notificationId, $channel);
    }

    public static function isValid(Notification $notification, string $channel, string $signature): bool
    {
        return hash_equals(self::signature($notification->id, $channel), $signature)
            && $notification->created_at->gt(now()->subDays((int) config('messaging.deep_link.ttl_days')));
    }

    /**
     * The in-app path when it stays on the frontend: it starts with one
     * slash and has no backslash or control characters. Null otherwise.
     */
    public static function safePath(?string $path): ?string
    {
        if ($path === null || ! str_starts_with($path, '/') || str_starts_with($path, '//')) {
            return null;
        }

        return preg_match('/[\x00-\x1F\x7F\\\\]/', $path) === 1 ? null : $path;
    }

    private static function signature(string $notificationId, string $channel): string
    {
        return substr(hash_hmac('sha256', $notificationId.'|'.$channel, 'deep-link|'.config('app.key')), 0, 16);
    }
}
