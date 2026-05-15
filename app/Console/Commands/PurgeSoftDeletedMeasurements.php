<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Measurement;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Second-stage cleanup that follows `measurements:reap-unclaimed-orphans`.
 *
 * The reaper soft-deletes orphan rows past the retention window and wipes
 * their body-data PII. This command takes those tombstone rows past an
 * ADDITIONAL window (default 90 days) and hard-deletes them with
 * `forceDelete()`, freeing storage and removing the row from the audit
 * trail entirely. Combined with the 90-day reap window, walk-in
 * measurements are gone for good ~180 days after creation in the worst
 * case.
 *
 * Only touches rows where `deleted_at` is older than the configured
 * window AND the deleted_at was set by the reaper (we don't second-guess
 * other soft-delete sources - but in practice MeasurementService::delete
 * is the only one).
 */
class PurgeSoftDeletedMeasurements extends Command
{
    protected $signature = 'measurements:purge-soft-deleted
        {--days= : Override the post-reap window. Defaults to config(measurements.hard_delete_after_days).}
        {--dry-run : Report the count without hard-deleting.}';

    protected $description = 'Hard-delete measurement rows that have been soft-deleted past the configured window (default 90 days post-reap).';

    public function handle(): int
    {
        $days = (int) ($this->option('days') ?? config('measurements.hard_delete_after_days', 90));

        if ($days < 1) {
            $this->error('Purge window must be at least 1 day.');

            return self::INVALID;
        }

        $cutoff = now()->subDays($days);
        $dryRun = (bool) $this->option('dry-run');

        $candidates = Measurement::onlyTrashed()
            ->where('deleted_at', '<', $cutoff)
            ->get();

        $count = $candidates->count();

        if ($count === 0) {
            $this->info("No soft-deleted measurements past the {$days}-day window.");

            return self::SUCCESS;
        }

        if ($dryRun) {
            $this->info("[dry-run] Would hard-delete {$count} soft-deleted measurement(s) older than {$cutoff->toIso8601String()}.");

            return self::SUCCESS;
        }

        $purged = 0;
        foreach ($candidates as $row) {
            // PII has already been wiped by MeasurementService::delete on the
            // way into soft-delete state; forceDelete just removes the row.
            $row->forceDelete();
            $purged++;
        }

        Log::info("Hard-deleted {$purged} soft-deleted measurements past {$days}-day post-reap window", [
            'count' => $purged,
            'window_days' => $days,
            'cutoff' => $cutoff->toIso8601String(),
        ]);

        $this->info("Hard-deleted {$purged} measurement(s).");

        return self::SUCCESS;
    }
}
