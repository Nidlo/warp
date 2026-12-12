<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\ScanJobErrorCategory;
use App\Enums\ScanJobStatus;
use App\Services\Measurement\MeasurementPhotoStorage;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Storage;

/**
 * One AI body-scan attempt. The synchronous mutation 504'd at the proxy
 * for any scan that took more than ~60s (HMR2 with cold SMPL load needs
 * 30-60s routinely). `ExtractAiMeasurements` now persists the upload,
 * creates this row, dispatches `RunAiMeasurementScan`, and returns the
 * jobId immediately - the FE polls (Sprint 33a) or subscribes to Reverb
 * (Sprint 33b) for completion.
 *
 * @property string $id
 * @property string $user_id
 * @property ScanJobStatus $status
 * @property string $front_image_path
 * @property string|null $side_image_path
 * @property int|null $height_cm
 * @property array<string, mixed>|null $result_data
 * @property string|null $ai_photo_consent_id
 * @property ScanJobErrorCategory|null $error_category
 * @property string|null $error_message
 * @property \Illuminate\Support\Carbon|null $started_at
 * @property \Illuminate\Support\Carbon|null $completed_at
 * @property \Illuminate\Support\Carbon $expires_at
 * @property \Illuminate\Support\Carbon $created_at
 * @property \Illuminate\Support\Carbon $updated_at
 */
class MeasurementScanJob extends Model
{
    /** @use HasFactory<\Database\Factories\MeasurementScanJobFactory> */
    use HasFactory, HasUuids;

    /** Disk where front/side images persist while the job is alive. */
    public const STORAGE_DISK = 'local';

    /** How long failed jobs retain their images for retry. */
    public const RETENTION_HOURS = 24;

    protected $fillable = [
        'user_id',
        'status',
        'front_image_path',
        'side_image_path',
        'height_cm',
        'reference_object_cm',
        'use_estimated_height',
        'ai_photo_consent_id',
        'result_data',
        'error_category',
        'error_message',
        'started_at',
        'completed_at',
        'expires_at',
    ];

    protected function casts(): array
    {
        return [
            'status' => ScanJobStatus::class,
            'error_category' => ScanJobErrorCategory::class,
            'result_data' => 'array',
            'height_cm' => 'integer',
            'reference_object_cm' => 'decimal:2',
            'use_estimated_height' => 'boolean',
            'started_at' => 'datetime',
            'completed_at' => 'datetime',
            'expires_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Mark the job as actively running. Idempotent - re-entry from a
     * retried queue worker is treated as the original run continuing.
     */
    public function markRunning(): void
    {
        $this->forceFill([
            'status' => ScanJobStatus::Running,
            'started_at' => $this->started_at ?? now(),
        ])->save();
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function markCompleted(array $data): void
    {
        $this->forceFill([
            'status' => ScanJobStatus::Completed,
            'result_data' => $data,
            'completed_at' => now(),
            // Completed jobs are useful for ~5 minutes (just long enough for
            // the FE to fetch the final state before navigating into review).
            // The measurement record itself owns the data after save.
            'expires_at' => now()->addMinutes(5),
        ])->save();
    }

    public function markFailed(ScanJobErrorCategory $category, string $message): void
    {
        $this->forceFill([
            'status' => $category === ScanJobErrorCategory::ImageQuality
                ? ScanJobStatus::ImageRejected
                : ScanJobStatus::Failed,
            'error_category' => $category,
            'error_message' => $message,
            'completed_at' => now(),
        ])->save();
    }

    /** Disk-backed reader for the front image - used by the worker job. */
    public function frontImageContents(): string
    {
        return Storage::disk(self::STORAGE_DISK)->get($this->front_image_path) ?? '';
    }

    public function sideImageContents(): ?string
    {
        if ($this->side_image_path === null) {
            return null;
        }

        return Storage::disk(self::STORAGE_DISK)->get($this->side_image_path);
    }

    /**
     * Delete the on-disk uploads. Called by `PurgeExpiredScanJobs` on
     * expiry; safe to call multiple times (Storage::delete is idempotent).
     */
    public function deleteImages(): void
    {
        $disk = Storage::disk(self::STORAGE_DISK);
        $disk->delete($this->front_image_path);
        if ($this->side_image_path !== null) {
            $disk->delete($this->side_image_path);
        }
    }

    /**
     * Delete the job with its uploads and, when no saved measurement adopted
     * it, the body photo the scan stored before the user decided to save.
     */
    public function purge(MeasurementPhotoStorage $photos): void
    {
        $this->deleteImages();

        $publicId = $this->result_data['photoPublicId'] ?? null;
        if (is_string($publicId) && $publicId !== ''
            && ! Measurement::query()->where('photo_public_id', $publicId)->exists()) {
            $disk = $this->result_data['photoDisk'] ?? null;
            $photos->delete($publicId, is_string($disk) ? $disk : null);
        }

        $this->delete();
    }
}
