<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Fitscan\CorrectionExportService;
use Illuminate\Console\Command;

/**
 * Drop JSONL exports older than `--days` from the
 * `fitscan-training/` directory.
 *
 *   php artisan fitscan:purge-correction-exports
 *   php artisan fitscan:purge-correction-exports --days=30
 *
 * Wired to the daily scheduler so deleted users' rows can't outlive
 * the retention window in already-exported files. The live
 * `correction_examples` view already filters soft-deleted rows; this
 * command bounds the "but the JSONL on disk still has them" gap.
 */
class FitscanPurgeCorrectionExports extends Command
{
    protected $signature = 'fitscan:purge-correction-exports
                            {--days=90 : Retention window in days; files older than this are deleted}';

    protected $description = 'Delete cached Fitscan correction-export JSONL files older than the retention window';

    public function handle(CorrectionExportService $service): int
    {
        $days = (int) $this->option('days');
        if ($days < 1) {
            $this->error("--days must be >= 1, got {$days}.");

            return self::INVALID;
        }

        $removed = $service->purgeOlderThan($days);

        $this->info(sprintf(
            'Purged %d export file%s older than %d days.',
            $removed,
            $removed === 1 ? '' : 's',
            $days,
        ));

        return self::SUCCESS;
    }
}
