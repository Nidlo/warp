<?php

declare(strict_types=1);

namespace App\Services\Measurement;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class AiMeasurementService
{
    public function __construct(
        private readonly MeasurementPhotoStorage $photoStorage,
    ) {}

    /**
     * Field mapping from Live-Measurements-Api response to StitchHub schema.
     *
     * @var array<string, array{section: string, field: string}>
     */
    private const FIELD_MAP = [
        'shoulder_width' => ['section' => 'upper_body', 'field' => 'shoulder'],
        'chest_circumference' => ['section' => 'upper_body', 'field' => 'bust'],
        'waist' => ['section' => 'upper_body', 'field' => 'waist'],
        'neck' => ['section' => 'upper_body', 'field' => 'neck'],
        'arm_length' => ['section' => 'upper_body', 'field' => 'arm_length'],
        'shirt_length' => ['section' => 'upper_body', 'field' => 'back_length'],
        'hip' => ['section' => 'lower_body', 'field' => 'hips'],
        'thigh_circumference' => ['section' => 'lower_body', 'field' => 'thigh'],
        'trouser_length' => ['section' => 'lower_body', 'field' => 'inseam'],
    ];

    /**
     * Extract body measurements from uploaded photos via the AI service.
     *
     * `landmarks` is forward-compatible (S2.5): when the upstream service
     * is the new Fitscan it returns a top-level `landmarks` map of
     * `{name: {x, y, visibility}}`; the legacy Live-Measurements-Api
     * doesn't, so we surface it as null and the frontend gracefully
     * skips the overlay.
     *
     * `photo_url` + `photo_public_id` + `photo_disk` (S2.5c) — the front
     * image is persisted via `MeasurementPhotoStorage`, which routes to
     * the configured driver (local by default, ImageKit/Backblaze when
     * the env opts in). The triplet is what `MeasurementService::create`
     * needs to build the `photoUrl` URL at read time. Best-effort: if
     * the upload fails we still return the measurements (the user can
     * save the profile without an overlay-on-revisit).
     *
     * `degraded_modes` (FS-NIDLO-VALID-03) — when Fitscan emits structured
     * signals about the run (e.g. `["validators_disagree"]` when rule +
     * Claude validators disagreed on `is_valid`), surface them so the
     * frontend can render a "manual review recommended" badge. Always
     * an array; empty when nothing degraded. Older Fitscan builds that
     * don't emit the field surface as `[]`.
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
    ): array {
        $url = config('services.fitscan.url');
        $timeout = (int) config('services.fitscan.timeout', 30);

        // Stream the upload via fopen() rather than getContent() — `getContent()`
        // pulls the whole file (up to 10MB per MediaValidator cap) into PHP
        // memory, then Guzzle copies it again into its own buffer. fopen + 'rb'
        // hands Guzzle a stream resource so the bytes flow chunked to Fitscan.
        // (BE-NIDLO-MEAS-03 / BE-M4)
        try {
            $request = Http::timeout($timeout)
                ->attach('front', fopen($frontImage->getRealPath(), 'rb'), $frontImage->getClientOriginalName());

            if ($sideImage) {
                $request = $request->attach('left_side', fopen($sideImage->getRealPath(), 'rb'), $sideImage->getClientOriginalName());
            }

            // Height is sent as form data, not file attachment
            $formData = [];
            if ($heightCm !== null) {
                $formData['height_cm'] = (string) $heightCm;
            }

            $response = $request->post("{$url}/upload_images", $formData);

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

            // The Flask API nests measurements under a "measurements" key
            $measurementData = $apiData['measurements'] ?? $apiData;

            // S2.5c — best-effort photo persistence on the configured
            // disk (local default; ImageKit/Backblaze when env opts in).
            // A failure logs but doesn't fail the whole extraction —
            // the user can still save the measurement profile, just
            // without the overlay-on-revisit.
            $photo = $this->photoStorage->store($frontImage);

            return [
                'success' => true,
                'data' => $this->mapResponse($measurementData),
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
     * Pull MediaPipe landmark coordinates out of the AI service's response,
     * if it carries them. The new Fitscan service emits a top-level
     * `landmarks` map; the legacy Flask Live-Measurements-Api doesn't.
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
     * Always returns a list[str]; empty when the field is absent
     * (legacy Fitscan) or malformed. (FS-NIDLO-VALID-03)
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
     * Map the Flask API response to StitchHub measurement schema.
     *
     * @param  array<string, mixed>  $apiData
     * @return array<string, array<string, float|null>>
     */
    private function mapResponse(array $apiData): array
    {
        $measurements = config('blueprint.measurement_fields');
        $result = [];

        // Initialize all sections with null values
        foreach ($measurements as $section => $fields) {
            $result[$section] = array_fill_keys($fields, null);
        }

        // Map API response fields to our schema
        foreach (self::FIELD_MAP as $apiField => $mapping) {
            if (isset($apiData[$apiField]) && is_numeric($apiData[$apiField])) {
                $result[$mapping['section']][$mapping['field']] = round((float) $apiData[$apiField], 1);
            }
        }

        return $result;
    }
}
