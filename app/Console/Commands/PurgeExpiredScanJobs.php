<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Measurement;
use App\Models\MeasurementScanJob;
use App\Services\Measurement\MeasurementPhotoStorage;
use Illuminate\Console\Command;

/**
 * Daily sweep of `measurement_scan_jobs` rows whose `expires_at` has
 * passed. Failed jobs hold their images for 24h so the user can retry
 * with the same photos; completed jobs hold for 5min just long enough
 * for the FE poll to land before the measurement record takes ownership.
 *
 * Schedule via `routes/console.php`:
 *   Schedule::command('scan-jobs:purge-expired')->daily();
 */
class PurgeExpiredScanJobs extends Command
{
    protected $signature = 'scan-jobs:purge-expired';

    protected $description = 'Delete expired AI body-scan job rows + their uploaded images.';

    public function handle(MeasurementPhotoStorage $photos): int
    {
        $expired = MeasurementScanJob::query()
            ->where('expires_at', '<', now())
            ->get();

        $purged = 0;
        foreach ($expired as $job) {
            $job->deleteImages();
            $this->deleteUnsavedScanPhoto($job, $photos);
            $job->delete();
            $purged++;
        }

        $this->info("Purged {$purged} expired scan jobs.");

        return self::SUCCESS;
    }

    /**
     * A scan stores its photo before the user decides to save the result.
     * When the scan expires and no measurement adopted that photo, the
     * body photo would otherwise sit in storage forever.
     */
    private function deleteUnsavedScanPhoto(MeasurementScanJob $job, MeasurementPhotoStorage $photos): void
    {
        $publicId = $job->result_data['photoPublicId'] ?? null;
        if (! is_string($publicId) || $publicId === '') {
            return;
        }

        if (Measurement::query()->where('photo_public_id', $publicId)->exists()) {
            return;
        }

        $disk = $job->result_data['photoDisk'] ?? null;
        $photos->delete($publicId, is_string($disk) ? $disk : null);
    }
}
