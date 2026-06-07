<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\DesignerProfile;
use Illuminate\Console\Command;

/**
 * Re-evaluates every designer's internal performance-review flag from live
 * order data. A designer is flagged when their grace-adjusted on-time rate is
 * genuinely poor over a meaningful sample (thresholds in config/designer_stats),
 * and unflagged once they recover. Runs on a schedule so the ops review queue
 * stays current without manual sweeps.
 */
class RecomputeDesignerPerformanceFlags extends Command
{
    protected $signature = 'designers:recompute-performance-flags
                            {--dry-run : Report flag changes without persisting}';

    protected $description = 'Recompute the internal performance-review flag for all designers';

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $profiles = DesignerProfile::query()->get();

        if ($profiles->isEmpty()) {
            $this->info('No designer profiles found.');

            return self::SUCCESS;
        }

        $changed = 0;

        foreach ($profiles as $profile) {
            if ($dryRun) {
                $reason = app(\App\Services\Profile\DesignerStatsService::class)
                    ->performanceFlagReason($profile->user_id);
                $now = $reason !== null;
                $before = $profile->performance_flagged_at !== null;
                if ($now !== $before || ($now && $profile->performance_flag_reason !== $reason)) {
                    $changed++;
                    $this->line(sprintf('  %s: %s', $profile->id, $reason ?? 'cleared'));
                }

                continue;
            }

            if ($profile->syncPerformanceFlag()) {
                $changed++;
            }
        }

        $verb = $dryRun ? 'would change' : 'changed';
        $this->info(sprintf('Done: %d of %d designer flag(s) %s.', $changed, $profiles->count(), $verb));

        return self::SUCCESS;
    }
}
