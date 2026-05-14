<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Measurement;
use App\Services\Measurement\MeasurementService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Daily retention reaper for walk-in measurements that never got
 * claimed. Selects rows that are pending (user_id IS NULL + a
 * pending_client_phone) and older than the retention window
 * (config('measurements.orphan_retention_days'), default 90).
 *
 * Routes deletion through MeasurementService::delete so the
 * body-data PII is wiped and the row is soft-deleted (audit-trail
 * via deleted_at, but no PII remaining). A separate hard-delete
 * purge for very old soft-deletes is a follow-up.
 */
class ReapUnclaimedOrphanMeasurements extends Command
{
    protected $signature = 'measurements:reap-unclaimed-orphans
        {--days= : Override the retention window. Defaults to config(measurements.orphan_retention_days).}
        {--dry-run : Report the count without deleting.}';

    protected $description = 'Soft-delete walk-in measurements that have sat unclaimed past the retention window (default 90 days).';

    public function __construct(
        private readonly MeasurementService $measurementService,
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        $days = (int) ($this->option('days') ?? config('measurements.orphan_retention_days', 90));

        if ($days < 1) {
            $this->error('Retention window must be at least 1 day.');

            return self::INVALID;
        }

        $cutoff = now()->subDays($days);
        $dryRun = (bool) $this->option('dry-run');

        $orphans = Measurement::query()
            ->pending()
            ->where('created_at', '<', $cutoff)
            ->get();

        $count = $orphans->count();

        if ($count === 0) {
            $this->info("No unclaimed orphan measurements past the {$days}-day window.");

            return self::SUCCESS;
        }

        if ($dryRun) {
            $this->info("[dry-run] Would reap {$count} unclaimed orphan measurement(s) older than {$cutoff->toIso8601String()}.");

            return self::SUCCESS;
        }

        $reaped = 0;
        foreach ($orphans as $orphan) {
            $this->measurementService->delete($orphan);
            $reaped++;
        }

        Log::info("Reaped {$reaped} unclaimed orphan measurements past {$days}-day retention", [
            'count' => $reaped,
            'retention_days' => $days,
            'cutoff' => $cutoff->toIso8601String(),
        ]);

        $this->info("Reaped {$reaped} unclaimed orphan measurement(s).");

        return self::SUCCESS;
    }
}
