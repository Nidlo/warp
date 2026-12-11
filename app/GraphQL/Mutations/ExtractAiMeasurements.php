<?php

declare(strict_types=1);

namespace App\GraphQL\Mutations;

use App\Jobs\RunAiMeasurementScan;
use App\Models\AiPhotoConsent;
use App\Models\MeasurementScanJob;
use App\Models\User;
use App\Services\Media\MediaValidator;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Sprint 33a - converts the scan from blocking to queued.
 *
 * Before: this resolver called `AiMeasurementService` directly and held
 * the HTTP connection open for 30-90s while Fitscan ran. Caddy in front
 * of valet 504'd at ~60s, so any HMR2-enabled scan dropped on the floor.
 *
 * Now: validate images → persist them on the local disk under
 * `scan-jobs/{uuid}/` → create a `MeasurementScanJob` row → dispatch
 * `RunAiMeasurementScan` to the queue → return the job row immediately
 * so the FE can poll (or, in Sprint 33b, subscribe via Reverb).
 *
 * The persisted images double as the retry source - if the job fails,
 * the FE can re-submit without re-prompting the user for the camera roll.
 */
final readonly class ExtractAiMeasurements
{
    /** Plausible adult-stature band; same as the old resolver. */
    private const HEIGHT_MIN_CM = 50;

    private const HEIGHT_MAX_CM = 250;

    public function __construct(
        private MediaValidator $validator,
    ) {}

    /**
     * @param  array{frontImage: UploadedFile, sideImage?: UploadedFile, heightCm?: float, referenceObjectCm?: float, useEstimatedHeight?: bool}  $args
     */
    public function __invoke(mixed $root, array $args): MeasurementScanJob
    {
        // Validate before paying the persistence + queue cost. A hostile
        // upload should bounce here, not after the worker spins up.
        $this->validator->validateImage($args['frontImage'], 'frontImage');
        if (isset($args['sideImage'])) {
            $this->validator->validateImage($args['sideImage'], 'sideImage');
        }

        /** @var User $user */
        $user = Auth::user();

        // Sprint 35 - when the user explicitly asks the system to estimate
        // their height from the photo, skip BOTH the manual input AND the
        // stored fallback. Claude (downstream in Fitscan) does the actual
        // estimation. The user is opting out of providing a number, full
        // stop, so don't silently use a stale stored value.
        $useEstimatedHeight = (bool) ($args['useEstimatedHeight'] ?? false);
        $heightCm = $useEstimatedHeight ? null : $this->resolveHeightCm($args, $user);

        // Sprint 34 Phase D - optional reference-object size in cm. When
        // the user holds a known-size object visibly in the photo (credit
        // card ≈ 8.56 cm, A4 = 21 cm), Fitscan calibrates pixel-to-cm
        // directly from it instead of relying on the user-typed height.
        // Eliminates the "I typed 170 but I'm actually 177" 4% scale tax
        // on every other measurement.
        $referenceObjectCm = null;
        if (isset($args['referenceObjectCm'])) {
            $ref = (float) $args['referenceObjectCm'];
            // Plausible reference objects span credit card (≈8.5cm) to A2
            // sheet (≈59cm); reject anything outside a sane band.
            if ($ref < 1.0 || $ref > 100.0) {
                throw ValidationException::withMessages([
                    'referenceObjectCm' => ['Reference object size must be between 1 and 100 cm.'],
                ]);
            }
            $referenceObjectCm = $ref;
        }

        $consentId = $this->usableConsentId($args['consentId'] ?? null, $user);

        $jobId = (string) Str::uuid();
        $disk = Storage::disk(MeasurementScanJob::STORAGE_DISK);

        $frontPath = "scan-jobs/{$jobId}/front.".$this->safeExtension($args['frontImage']);
        $disk->put($frontPath, file_get_contents($args['frontImage']->getRealPath()));

        $sidePath = null;
        if (isset($args['sideImage'])) {
            $sidePath = "scan-jobs/{$jobId}/side.".$this->safeExtension($args['sideImage']);
            $disk->put($sidePath, file_get_contents($args['sideImage']->getRealPath()));
        }

        $job = MeasurementScanJob::query()->create([
            'id' => $jobId,
            'user_id' => $user->id,
            // Explicit so the fresh-from-create model has the attribute
            // populated - Eloquent's create() doesn't apply DB defaults
            // back onto the instance.
            'status' => \App\Enums\ScanJobStatus::Queued,
            'front_image_path' => $frontPath,
            'side_image_path' => $sidePath,
            'height_cm' => $heightCm !== null ? (int) round($heightCm) : null,
            'reference_object_cm' => $referenceObjectCm,
            'use_estimated_height' => $useEstimatedHeight,
            'ai_photo_consent_id' => $consentId,
            // Retention window covers a leisurely retry; the worker bumps
            // this down to 5 minutes once it stamps `completed`.
            'expires_at' => now()->addHours(MeasurementScanJob::RETENTION_HOURS),
        ]);

        RunAiMeasurementScan::dispatch($job->id);

        return $job;
    }

    /**
     * The consent must be the caller's own, still in force, and not already
     * used for another scan: one consent covers one photo.
     */
    private function usableConsentId(?string $consentId, User $user): ?string
    {
        if ($consentId === null || $consentId === '') {
            return null;
        }

        $consent = AiPhotoConsent::query()
            ->whereKey($consentId)
            ->where('user_id', $user->id)
            ->whereNull('revoked_at')
            ->doesntHave('scanJob')
            ->first();

        if ($consent === null) {
            throw ValidationException::withMessages([
                'consentId' => ['Please confirm the AI check again before scanning.'],
            ]);
        }

        return $consent->id;
    }

    /**
     * Same cascade as before, persisted on the user so repeat scans don't
     * re-prompt. The actual height now lives on the job row too so a
     * stored-but-corrected value flows through one consistent path.
     *
     * @param  array{heightCm?: float}  $args
     */
    private function resolveHeightCm(array $args, User $user): float
    {
        if (isset($args['heightCm'])) {
            $height = (float) $args['heightCm'];
            if ($height < self::HEIGHT_MIN_CM || $height > self::HEIGHT_MAX_CM) {
                throw ValidationException::withMessages([
                    'heightCm' => [sprintf(
                        'Height must be between %d and %d cm.',
                        self::HEIGHT_MIN_CM,
                        self::HEIGHT_MAX_CM,
                    )],
                ]);
            }

            $rounded = (int) round($height);
            if ($user->height_cm !== $rounded) {
                $user->forceFill(['height_cm' => $rounded])->save();
            }

            return $height;
        }

        if ($user->height_cm !== null) {
            return (float) $user->height_cm;
        }

        throw ValidationException::withMessages([
            'heightCm' => ['Please enter your height in cm so we can scale the measurements. We\'ll remember it for next time.'],
        ]);
    }

    private function safeExtension(UploadedFile $file): string
    {
        $ext = strtolower((string) $file->getClientOriginalExtension());

        // Allowlist - anything weirder gets normalised to .jpg so the disk
        // path never carries attacker-controlled extensions.
        return in_array($ext, ['jpg', 'jpeg', 'png', 'webp'], true)
            ? $ext
            : 'jpg';
    }
}
