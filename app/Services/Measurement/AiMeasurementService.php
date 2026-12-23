<?php

declare(strict_types=1);

namespace App\Services\Measurement;

use App\Services\Fitscan\FitscanIntegrationSettings;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class AiMeasurementService
{
    public function __construct(
        private readonly MeasurementPhotoStorage $photoStorage,
        private readonly FitscanIntegrationSettings $fitscan,
    ) {}

    /**
     * Field mapping from Fitscan `/api/v1/measure` response to the Nidlo
     * measurement schema. Fitscan emits each metric as a flat top-level
     * `<name>_cm` field containing `{value_cm, confidence, source}` - keys we
     * unwrap in `mapResponse()`. The previous Flask `Live-Measurements-Api`
     * mapping (flat floats: shoulder_width, chest_circumference, etc.) was
     * dropped when the upstream service migrated.
     *
     * @var array<string, array{section: string, field: string}>
     */
    private const FIELD_MAP = [
        'shoulder_cm' => ['section' => 'upper_body', 'field' => 'shoulder'],
        'bust_cm' => ['section' => 'upper_body', 'field' => 'bust'],
        'under_breast_waist_cm' => ['section' => 'upper_body', 'field' => 'underbust'],
        'waist_cm' => ['section' => 'upper_body', 'field' => 'waist'],
        'neck_cm' => ['section' => 'upper_body', 'field' => 'neck'],
        'sleeve_length_cm' => ['section' => 'upper_body', 'field' => 'arm_length'],
        'around_arm_cm' => ['section' => 'upper_body', 'field' => 'bicep'],
        'around_arm_3_4_cm' => ['section' => 'upper_body', 'field' => 'around_arm_3_4'],
        'wrist_cm' => ['section' => 'upper_body', 'field' => 'wrist'],
        'nape_to_waist_cm' => ['section' => 'upper_body', 'field' => 'back_length'],
        // Sprint 36 - booth coverage. Fields the AI model already produces
        // but were not previously surfaced through GraphQL → FE.
        'across_back_cm' => ['section' => 'upper_body', 'field' => 'across_back'],
        'across_chest_cm' => ['section' => 'upper_body', 'field' => 'across_chest'],
        'nipple_to_nipple_cm' => ['section' => 'upper_body', 'field' => 'nipple_to_nipple'],
        'hip_cm' => ['section' => 'lower_body', 'field' => 'hips'],
        'thigh_cm' => ['section' => 'lower_body', 'field' => 'thigh'],
        'inseam_cm' => ['section' => 'lower_body', 'field' => 'inseam'],
        'outseam_cm' => ['section' => 'lower_body', 'field' => 'outseam'],
        'knee_cm' => ['section' => 'lower_body', 'field' => 'knee'],
        'ankle_cm' => ['section' => 'lower_body', 'field' => 'ankle'],
        'hip_depth_cm' => ['section' => 'lower_body', 'field' => 'hip_depth'],
        'height_cm' => ['section' => 'vertical', 'field' => 'full_height'],
        'shoulder_to_nipple_cm' => ['section' => 'vertical', 'field' => 'shoulder_to_nipple'],
        'shoulder_to_underbust_cm' => ['section' => 'vertical', 'field' => 'shoulder_to_underbust'],
        'shoulder_to_waist_cm' => ['section' => 'vertical', 'field' => 'shoulder_to_waist'],
        'shoulder_to_hip_cm' => ['section' => 'vertical', 'field' => 'shoulder_to_hip'],
        'waist_to_knee_cm' => ['section' => 'vertical', 'field' => 'waist_to_knee'],
        'waist_to_floor_cm' => ['section' => 'vertical', 'field' => 'waist_to_floor'],
    ];

    /**
     * Extract body measurements from a front photo via Fitscan.
     *
     * Fitscan's `/api/v1/measure` accepts a single image; `sideImage`, when
     * supplied, is accepted by the GraphQL surface for forward compatibility
     * (we still persist it via `MeasurementPhotoStorage` for the user's own
     * reference) but is NOT sent to the model - the current pipeline is
     * front-view-only. `heightCm` is required: Fitscan needs either it or
     * `reference_object_cm` to convert pixel measurements to centimetres.
     *
     * `subjectId` (an opaque per-end-user identifier - the authenticated
     * Laravel user UUID) is required to enable Claude-vision landmark
     * verification on Fitscan's side. Without it Fitscan still runs the CV
     * pipeline but skips third-party validation.
     *
     * `photo_url` + `photo_public_id` + `photo_disk` (S2.5c) - the front
     * image is persisted via `MeasurementPhotoStorage`, which routes to the
     * configured driver (local by default, ImageKit/Backblaze when env opts
     * in). Best-effort: a failed upload still returns measurements; the
     * user can save the profile without an overlay-on-revisit.
     *
     * `degraded_modes` (FS-NIDLO-VALID-03) - Fitscan emits structured
     * signals about the run (e.g. `["validators_disagree"]` when rule +
     * Claude validators disagreed). Always an array; empty when nothing
     * degraded.
     *
     * @return array{
     *     success: bool,
     *     data?: array<string, array<string, float|null>>,
     *     landmarks?: array<string, array<string, float>>|null,
     *     photo_url?: ?string,
     *     photo_public_id?: ?string,
     *     photo_disk?: ?string,
     *     degraded_modes?: list<string>,
     *     error?: string
     * }
     */
    public function extractMeasurements(
        UploadedFile $frontImage,
        ?UploadedFile $sideImage = null,
        ?float $heightCm = null,
        ?float $referenceObjectCm = null,
        bool $useEstimatedHeight = false,
        ?string $subjectId = null,
    ): array {
        return $this->doExtract(
            frontImagePath: $frontImage->getRealPath(),
            frontImageName: $frontImage->getClientOriginalName(),
            sideImagePath: $sideImage?->getRealPath(),
            sideImageName: $sideImage?->getClientOriginalName(),
            heightCm: $heightCm,
            referenceObjectCm: $referenceObjectCm,
            useEstimatedHeight: $useEstimatedHeight,
            subjectId: $subjectId,
            persistPhotoFrom: $frontImage,
        );
    }

    /**
     * Path-based variant for the queued `RunAiMeasurementScan` job. The job
     * deserialises from the queue with no `UploadedFile` available - only
     * the persisted on-disk path. Behaviour is identical to
     * `extractMeasurements()` except `MeasurementPhotoStorage` isn't invoked
     * (the scan-job already owns the image; the saved measurement record
     * will store its own copy from the user's review-step submission).
     *
     * @return array{
     *     success: bool,
     *     data?: array<string, array<string, float|null>>,
     *     landmarks?: array<string, array<string, float>>|null,
     *     photo_url?: ?string,
     *     photo_public_id?: ?string,
     *     photo_disk?: ?string,
     *     degraded_modes?: list<string>,
     *     error?: string
     * }
     */
    public function extractMeasurementsFromPath(
        string $frontImagePath,
        ?string $sideImagePath = null,
        ?float $heightCm = null,
        ?float $referenceObjectCm = null,
        bool $useEstimatedHeight = false,
        ?string $subjectId = null,
    ): array {
        // Sprint 36 - persist on the queued path too. The previous
        // contract assumed the FE would re-upload on save, but the
        // async polling flow discards the original File reference long
        // before the user clicks "Save", so photo_url was always null
        // in the response and the saved Measurement row had no photo
        // to overlay landmarks on at review-time. Wrap the on-disk
        // path in a SymfonyUploadedFile (test=true bypasses the
        // is_uploaded_file() safety check) so the existing
        // MeasurementPhotoStorage contract still holds. Falls back to
        // null if the path vanished between queue and run.
        $persist = is_file($frontImagePath)
            ? new UploadedFile(
                $frontImagePath,
                basename($frontImagePath),
                mime_content_type($frontImagePath) ?: null,
                null,
                true,
            )
            : null;

        return $this->doExtract(
            frontImagePath: $frontImagePath,
            frontImageName: basename($frontImagePath),
            sideImagePath: $sideImagePath,
            sideImageName: $sideImagePath !== null ? basename($sideImagePath) : null,
            heightCm: $heightCm,
            referenceObjectCm: $referenceObjectCm,
            useEstimatedHeight: $useEstimatedHeight,
            subjectId: $subjectId,
            persistPhotoFrom: $persist,
        );
    }

    /**
     * Shared HTTP-to-Fitscan flow. Stream the upload via fopen() rather
     * than getContent() - `getContent()` pulls the whole file (up to 10MB
     * per MediaValidator cap) into PHP memory, then Guzzle copies it
     * again into its own buffer. fopen + 'rb' hands Guzzle a stream
     * resource so bytes flow chunked to Fitscan. (BE-NIDLO-MEAS-03 / BE-M4)
     *
     * @return array<string, mixed>
     */
    private function doExtract(
        string $frontImagePath,
        string $frontImageName,
        ?string $sideImagePath,
        ?string $sideImageName,
        ?float $heightCm,
        ?float $referenceObjectCm,
        bool $useEstimatedHeight,
        ?string $subjectId,
        ?UploadedFile $persistPhotoFrom,
    ): array {
        $url = $this->fitscan->baseUrl();
        if ($url === '') {
            $url = (string) config('services.fitscan.url', '');
        }
        $timeout = (int) config('services.fitscan.timeout', 30);

        try {
            $request = Http::timeout($timeout)
                ->attach('image', fopen($frontImagePath, 'rb'), $frontImageName);

            // Sprint 34 Phase B - forward the side photo to Fitscan as the
            // `side_image` part. Fitscan reads body DEPTH from its
            // silhouette instead of guessing depth = width × 0.6 - the
            // single biggest accuracy improvement for circumferences.
            if ($sideImagePath !== null && $sideImageName !== null) {
                $request = $request->attach(
                    'side_image',
                    fopen($sideImagePath, 'rb'),
                    $sideImageName,
                );
            }

            $tenantKey = $this->fitscan->tenantApiKey();
            if ($tenantKey !== '') {
                $request = $request->withHeaders(['X-API-Key' => $tenantKey]);
            }

            $formData = [];
            if ($heightCm !== null) {
                $formData['height_cm'] = (string) $heightCm;
            }
            if ($referenceObjectCm !== null) {
                $formData['reference_object_cm'] = (string) $referenceObjectCm;
            }
            if ($useEstimatedHeight) {
                $formData['estimate_height'] = 'true';
            }
            if ($subjectId !== null && $subjectId !== '') {
                $formData['subject_id'] = $subjectId;
            }

            $response = $request->post("{$url}/api/v1/measure", $formData);

            // A 422 with a code is a photo the user can retake (or a missing
            // height); its message is written to be shown as is.
            $retake = $response->status() === 422 ? $response->json('detail') : null;
            if (is_array($retake) && is_string($retake['code'] ?? null) && is_string($retake['message'] ?? null)) {
                return [
                    'success' => false,
                    'error' => $retake['message'],
                    'retake' => true,
                ];
            }

            if (! $response->successful()) {
                Log::warning('AI measurement service returned error', [
                    'status' => $response->status(),
                    'body' => $response->body(),
                ]);

                return [
                    'success' => false,
                    'error' => 'AI measurement service returned an error. Please try manual entry.',
                ];
            }

            $apiData = $response->json();

            // S2.5c - best-effort photo persistence on the configured disk.
            // Synchronous path persists from the UploadedFile here so the
            // measurement record gets a stable URL; the queued path skips
            // because the scan-job already owns the bytes and the saved
            // measurement record handles its own persistence on review.
            $photo = $persistPhotoFrom !== null
                ? $this->photoStorage->store($persistPhotoFrom)
                : [];

            return [
                'success' => true,
                'data' => $this->mapResponse($apiData),
                'landmarks' => $this->extractLandmarks($apiData),
                'photo_url' => $photo['url'] ?? null,
                'photo_public_id' => $photo['public_id'] ?? null,
                'photo_disk' => $photo['disk'] ?? null,
                'degraded_modes' => $this->extractDegradedModes($apiData),
            ];
        } catch (\Illuminate\Http\Client\ConnectionException $e) {
            Log::warning('AI measurement service connection failed', ['error' => $e->getMessage()]);

            return [
                'success' => false,
                'error' => 'AI measurement service is currently unavailable. Please try manual entry.',
            ];
        } catch (\Exception $e) {
            Log::error('AI measurement service unexpected error', ['error' => $e->getMessage()]);

            return [
                'success' => false,
                'error' => 'An unexpected error occurred. Please try manual entry.',
            ];
        }
    }

    /**
     * Pull MediaPipe landmark coordinates out of Fitscan's response. Fitscan
     * emits a top-level `landmarks` map of `{name: {x, y, visibility}}`.
     * Returns null when the field is absent or malformed so the frontend
     * can gracefully skip the photo overlay.
     *
     * @param  array<string, mixed>  $apiData
     * @return array<string, array<string, float>>|null
     */
    private function extractLandmarks(array $apiData): ?array
    {
        $landmarks = $apiData['landmarks'] ?? null;
        if (! is_array($landmarks) || $landmarks === []) {
            return null;
        }

        $clean = [];
        foreach ($landmarks as $name => $payload) {
            if (! is_string($name) || ! is_array($payload)) {
                continue;
            }
            $x = $payload['x'] ?? null;
            $y = $payload['y'] ?? null;
            if (! is_numeric($x) || ! is_numeric($y)) {
                continue;
            }
            $clean[$name] = [
                'x' => (float) $x,
                'y' => (float) $y,
                'visibility' => is_numeric($payload['visibility'] ?? null)
                    ? (float) $payload['visibility']
                    : 0.0,
            ];
        }

        return $clean === [] ? null : $clean;
    }

    /**
     * Pull `degraded_modes` from the Fitscan response, sanitising types.
     * Always returns a list[str]; empty when the field is absent (older
     * Fitscan builds) or malformed. (FS-NIDLO-VALID-03)
     *
     * @param  array<string, mixed>  $apiData
     * @return list<string>
     */
    private function extractDegradedModes(array $apiData): array
    {
        $modes = $apiData['degraded_modes'] ?? null;
        if (! is_array($modes)) {
            return [];
        }

        $clean = [];
        foreach ($modes as $mode) {
            if (is_string($mode) && $mode !== '') {
                $clean[] = $mode;
            }
        }

        return $clean;
    }

    /**
     * Map Fitscan's response payload to the Nidlo measurement schema.
     * Fitscan emits each metric as `{value_cm, confidence, source}` - we
     * unwrap `value_cm`. Unmapped sections / fields stay null so the FE
     * renders a "manual entry needed" indicator for them.
     *
     * @param  array<string, mixed>  $apiData
     * @return array<string, array<string, float|null>>
     */
    private function mapResponse(array $apiData): array
    {
        $measurements = config('blueprint.measurement_fields');
        $result = [];

        foreach ($measurements as $section => $fields) {
            $result[$section] = array_fill_keys($fields, null);
        }

        foreach (self::FIELD_MAP as $apiField => $mapping) {
            $entry = $apiData[$apiField] ?? null;
            // Fitscan nests under value_cm. Tolerate a bare numeric for
            // forward / backward compat - if the upstream service ever
            // simplifies the shape we don't break.
            $value = is_array($entry) ? ($entry['value_cm'] ?? null) : $entry;
            if (is_numeric($value)) {
                $result[$mapping['section']][$mapping['field']] = round((float) $value, 1);
            }
        }

        return $result;
    }
}
