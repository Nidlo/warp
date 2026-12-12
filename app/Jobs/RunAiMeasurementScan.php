<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Enums\ScanJobErrorCategory;
use App\Events\MeasurementScanCompleted;
use App\Models\MeasurementScanJob;
use App\Services\Measurement\AiMeasurementService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Runs the Fitscan body-measurement pipeline against a persisted scan-job
 * row. Reads the front (and optional side) image off the scan-jobs disk,
 * calls `AiMeasurementService`, writes the result back to the row, and
 * fires `MeasurementScanCompleted` so the FE can react.
 *
 * Timeout note: Fitscan + HMR2 on CPU takes 30-90s for a cold run; we
 * give the job 300s of headroom so a worker restart mid-pipeline doesn't
 * kill an otherwise-healthy scan.
 */
class RunAiMeasurementScan implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /** Generous over Fitscan's typical p99 - better to time out late than starve. */
    public int $timeout = 300;

    /** Single retry: Fitscan flakes (rare) shouldn't make the user re-shoot. */
    public int $tries = 2;

    public function __construct(
        public readonly string $scanJobId,
    ) {}

    public function handle(AiMeasurementService $aiService): void
    {
        $job = MeasurementScanJob::find($this->scanJobId);
        if ($job === null) {
            // GC ran while we were queued - treat as soft-noop.
            Log::warning('RunAiMeasurementScan: job vanished before run', [
                'scan_job_id' => $this->scanJobId,
            ]);

            return;
        }

        $job->markRunning();

        $disk = Storage::disk(MeasurementScanJob::STORAGE_DISK);
        $frontFullPath = $disk->path($job->front_image_path);
        $sideFullPath = $job->side_image_path !== null
            ? $disk->path($job->side_image_path)
            : null;

        try {
            $result = $aiService->extractMeasurementsFromPath(
                frontImagePath: $frontFullPath,
                sideImagePath: $sideFullPath,
                heightCm: $job->height_cm !== null ? (float) $job->height_cm : null,
                referenceObjectCm: $job->reference_object_cm !== null
                    ? (float) $job->reference_object_cm
                    : null,
                useEstimatedHeight: (bool) $job->use_estimated_height,
                // The consent id, not the user's id: Fitscan sends the photo
                // to the AI measurer only when a subject is present, so a
                // scan without consent stays on Nidlo's own measurer.
                subjectId: $job->ai_photo_consent_id,
            );

            if (! ($result['success'] ?? false)) {
                $job->markFailed(
                    ($result['retake'] ?? false)
                        ? ScanJobErrorCategory::ImageQuality
                        : $this->categoriseError($result['error'] ?? 'Unknown error.'),
                    (string) ($result['error'] ?? 'Unknown error.'),
                );
            } else {
                $job->markCompleted($this->shapeResult($result));
            }
        } catch (Throwable $e) {
            Log::error('RunAiMeasurementScan: unexpected exception', [
                'scan_job_id' => $job->id,
                'error' => $e->getMessage(),
            ]);
            $job->markFailed(ScanJobErrorCategory::Unknown, $e->getMessage());
        }

        // Always broadcast - completed/failed/image_rejected all interest the FE.
        MeasurementScanCompleted::dispatch($job->fresh());
    }

    /**
     * Heuristic mapping from the free-form error string to a category enum.
     * AiMeasurementService returns three canonical strings today; widen
     * here as we add more.
     */
    private function categoriseError(string $message): ScanJobErrorCategory
    {
        $lower = strtolower($message);

        return match (true) {
            str_contains($lower, 'unavailable') => ScanJobErrorCategory::UpstreamUnavailable,
            str_contains($lower, 'blurry') || str_contains($lower, 'image too small') => ScanJobErrorCategory::ImageQuality,
            str_contains($lower, 'returned an error') => ScanJobErrorCategory::UpstreamError,
            default => ScanJobErrorCategory::Unknown,
        };
    }

    /**
     * Lift the AiMeasurementService payload into the persisted result_data
     * shape - same field names the previous synchronous mutation returned
     * so the GraphQL type is unchanged.
     *
     * @param  array<string, mixed>  $result
     * @return array<string, mixed>
     */
    private function shapeResult(array $result): array
    {
        return [
            'data' => $result['data'] ?? null,
            'landmarks' => $result['landmarks'] ?? null,
            'photoUrl' => $result['photo_url'] ?? null,
            'photoPublicId' => $result['photo_public_id'] ?? null,
            'photoDisk' => $result['photo_disk'] ?? null,
            'degradedModes' => $result['degraded_modes'] ?? [],
        ];
    }
}
