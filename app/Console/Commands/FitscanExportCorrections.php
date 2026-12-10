<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Fitscan\CorrectionExportService;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/**
 * Step 1 of the Fitscan continuous-learning roadmap.
 *
 *   php artisan fitscan:export-corrections
 *   php artisan fitscan:export-corrections --since=2026-04-01
 *
 * Dumps every per-field row from the `correction_examples` view to a
 * JSONL file under `storage/app/private/fitscan-training/`. The
 * Python training pipeline (Phase 5, not built yet) consumes these
 * files. The split - Laravel exports / Python trains - keeps body-PII
 * inside the Laravel boundary even after a future ML pipeline lands.
 */
class FitscanExportCorrections extends Command
{
    protected $signature = 'fitscan:export-corrections
                            {--since= : ISO-8601 date (YYYY-MM-DD); only export rows confirmed at or after this instant}';

    protected $description = 'Dump AI-vs-human measurement deltas to a JSONL file for offline calibrator training';

    public function handle(CorrectionExportService $service): int
    {
        $since = null;
        $sinceArg = $this->option('since');
        if (is_string($sinceArg) && $sinceArg !== '') {
            try {
                $since = CarbonImmutable::parse($sinceArg)->startOfDay();
            } catch (\Throwable $e) {
                $this->error("Invalid --since date: {$sinceArg}. Use YYYY-MM-DD.");

                return self::INVALID;
            }
        }

        $result = $service->export($since);

        $this->info(sprintf(
            'Exported %d row%s to %s',
            $result['rows'],
            $result['rows'] === 1 ? '' : 's',
            $result['path'],
        ));
        $this->line("Absolute path: {$result['file']}");

        return self::SUCCESS;
    }
}
