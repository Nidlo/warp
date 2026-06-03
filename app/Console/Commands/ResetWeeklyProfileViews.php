<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\DesignerProfile;
use Illuminate\Console\Command;

/**
 * Zeros the rolling weekly view counter for every designer profile.
 * Paired with the end-of-week TTL in `TrackProfileView` so the dedup
 * key and the column flip back to zero at the same instant. The
 * all-time counter (`profile_views_count`) is intentionally left
 * alone - it accumulates one increment per unique viewer per week.
 *
 * Scheduled in `routes/console.php` for Monday 00:00 (matches Carbon's
 * default `startOfWeek`). Idempotent: a re-run on the same Monday
 * does nothing visible because the column is already zero.
 */
final class ResetWeeklyProfileViews extends Command
{
    protected $signature = 'profile-views:reset-weekly';

    protected $description = 'Zero the profile_views_this_week column on every designer profile.';

    public function handle(): int
    {
        $affected = DesignerProfile::query()
            ->where('profile_views_this_week', '>', 0)
            ->update(['profile_views_this_week' => 0]);

        $this->info("Reset profile_views_this_week on {$affected} profile(s).");

        return self::SUCCESS;
    }
}
