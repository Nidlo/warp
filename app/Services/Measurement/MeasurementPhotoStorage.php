<?php

declare(strict_types=1);

namespace App\Services\Measurement;

use App\Models\Measurement;
use App\Services\Media\ImageKitService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;

/**
 * Disk-pluggable storage for AI-extracted body-scan photos.
 *
 * The configured disk (`config('measurements.photo_disk')`) decides where
 * the photo physically lives:
 *
 *   - 'local'    - `storage/app/private/measurements/`. Default. The
 *                  GraphQL `photoUrl` resolver returns a signed Laravel
 *                  route that streams the file behind Sanctum auth.
 *   - 'imagekit' - uploaded via the existing ImageKitService. The
 *                  returned URL is stable so we cache it on the row.
 *   - 's3'       - Backblaze B2 (or any S3-compatible bucket). The
 *                  resolver returns a fresh `temporaryUrl` per query.
 *
 * Adding a new disk is one new branch in `store()`, `delete()`, and
 * `urlFor()` - the rest of the system stays disk-agnostic.
 */
class MeasurementPhotoStorage
{
    public function __construct(
        private readonly ImageKitService $imageKit,
    ) {}

    /**
     * Persist an uploaded photo on the configured disk. Returns null on
     * failure - callers fall back to "save measurements without a photo"
     * rather than blocking the whole AI extraction.
     *
     * @return array{url: ?string, public_id: string, disk: string}|null
     */
    public function store(UploadedFile $file): ?array
    {
        $disk = $this->configuredDisk();

        try {
            return match ($disk) {
                'imagekit' => $this->storeImageKit($file),
                's3' => $this->storeS3($file),
                default => $this->storeLocal($file),
            };
        } catch (\Throwable $e) {
            Log::warning('measurement photo upload failed', [
                'disk' => $disk,
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * Best-effort delete. A failure logs but never re-throws - the
     * measurement row has already been wiped + soft-deleted upstream;
     * a leftover asset is an orphan we sweep with retention tasks.
     */
    public function delete(?string $publicId, ?string $disk): void
    {
        if (! $publicId) {
            return;
        }

        $disk ??= 'local';

        try {
            match ($disk) {
                'imagekit' => $this->imageKit->delete($publicId),
                's3' => Storage::disk('s3')->delete($publicId),
                default => Storage::disk($this->localDiskName())->delete($publicId),
            };
        } catch (\Throwable $e) {
            Log::warning('measurement photo delete failed', [
                'disk' => $disk,
                'public_id' => $publicId,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Build the displayable URL for a stored measurement photo. Returns
     * null when the row has no photo. The URL shape depends on the disk:
     *
     *   - imagekit → the cached `photo_url` (CDN URL)
     *   - local    → signed route, expires per `photo_signed_url_ttl_minutes`
     *   - s3       → signed temporary URL, same TTL
     */
    public function urlFor(Measurement $measurement): ?string
    {
        $disk = $measurement->photo_disk ?? 'local';
        $publicId = $measurement->photo_public_id;

        if (! $publicId && ! $measurement->photo_url) {
            return null;
        }

        $ttl = (int) config('measurements.photo_signed_url_ttl_minutes', 30);

        return match ($disk) {
            'imagekit' => $measurement->photo_url,
            's3' => $publicId
                ? Storage::disk('s3')->temporaryUrl(
                    $publicId,
                    now()->addMinutes($ttl),
                )
                : $measurement->photo_url,
            default => URL::temporarySignedRoute(
                'measurements.photo',
                now()->addMinutes($ttl),
                ['measurement' => $measurement->id],
            ),
        };
    }

    /**
     * @return array{url: null, public_id: string, disk: 'local'}
     */
    private function storeLocal(UploadedFile $file): array
    {
        $diskName = $this->localDiskName();
        $extension = $file->guessExtension() ?: 'jpg';
        $name = sprintf('measurements/%s.%s', (string) Str::uuid(), $extension);

        Storage::disk($diskName)->putFileAs(
            'measurements',
            $file,
            basename($name),
        );

        return [
            'url' => null,
            'public_id' => $name,
            'disk' => 'local',
        ];
    }

    /**
     * @return array{url: ?string, public_id: ?string, disk: 'imagekit'}|null
     */
    private function storeImageKit(UploadedFile $file): ?array
    {
        $result = $this->imageKit->upload($file, 'measurements');

        if (empty($result['public_id'])) {
            return null;
        }

        return [
            'url' => $result['url'] ?? null,
            'public_id' => $result['public_id'],
            'disk' => 'imagekit',
        ];
    }

    /**
     * @return array{url: null, public_id: string, disk: 's3'}
     */
    private function storeS3(UploadedFile $file): array
    {
        $extension = $file->guessExtension() ?: 'jpg';
        $key = sprintf('measurements/%s.%s', (string) Str::uuid(), $extension);

        Storage::disk('s3')->putFileAs(
            'measurements',
            $file,
            basename($key),
        );

        return [
            'url' => null,
            'public_id' => $key,
            'disk' => 's3',
        ];
    }

    private function configuredDisk(): string
    {
        $disk = (string) config('measurements.photo_disk', 'local');

        return in_array($disk, ['local', 'imagekit', 's3'], true)
            ? $disk
            : 'local';
    }

    /**
     * Underlying Laravel disk used for the 'local' driver. Defaults to
     * 'local' (private `storage/app/private/`); tests can swap to
     * `Storage::fake('measurements')` and override this via config if
     * they want isolation.
     */
    private function localDiskName(): string
    {
        return (string) config('measurements.local_disk', 'local');
    }
}
