<?php

declare(strict_types=1);

namespace App\GraphQL\Mutations;

use App\Models\DesignerProfile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Redis;

/**
 * Increments a designer's profile view counters. Dedupe is per viewer
 * per ISO week: the same viewer hitting the same profile twenty times
 * a day counts ONCE for the week. Without this the
 * `profile_views_this_week` tile on the dashboard becomes "page loads
 * this week" - a designer F5-ing their own profile inflates it.
 *
 * Identity is the authenticated user id when present, falling back to
 * IP for anonymous traffic. The user-id path matters because a logged-
 * in designer on mobile data + home wifi should NOT count twice.
 *
 * The Redis key TTL is set to the seconds remaining until end-of-week,
 * which keeps it in lockstep with the weekly reset command
 * (`profile-views:reset-weekly`, scheduled Monday 00:00). When the
 * column flips back to zero, the dedup key has already expired, so a
 * returning viewer in the new week starts a fresh count.
 */
final readonly class TrackProfileView
{
    public function __invoke(mixed $_, array $args): bool
    {
        $slug = $args['slug'];

        $profile = DesignerProfile::query()
            ->where('slug', $slug)
            ->first();

        if (! $profile) {
            return false;
        }

        $cacheKey = self::dedupKey($slug);
        if (Redis::get($cacheKey)) {
            return true;
        }

        Redis::setex($cacheKey, self::secondsUntilEndOfWeek(), '1');

        $profile->increment('profile_views_count');
        $profile->increment('profile_views_this_week');

        return true;
    }

    /**
     * The Redis dedup key for the current viewer against `$slug`. Auth
     * user id when available - more accurate than IP across networks -
     * else IP, else the literal "unknown" so a missing remote addr
     * still produces a stable key (and still rate-limits).
     */
    private static function dedupKey(string $slug): string
    {
        $userId = Auth::id();
        if ($userId !== null) {
            return "profile_view:{$slug}:u:{$userId}";
        }

        $ip = request()->ip() ?? 'unknown';

        return "profile_view:{$slug}:ip:{$ip}";
    }

    /**
     * Seconds until the start of next ISO week (Monday 00:00). Always
     * >= 1 so Redis never receives a zero TTL (which would be permanent).
     * Public for the unit test - kept namespaced via the class so it's
     * not a free-floating helper.
     */
    public static function secondsUntilEndOfWeek(): int
    {
        $now = Carbon::now();
        $nextWeekStart = $now->copy()->startOfWeek()->addWeek();
        $seconds = $nextWeekStart->diffInSeconds($now, absolute: true);

        return max(1, (int) $seconds);
    }
}
