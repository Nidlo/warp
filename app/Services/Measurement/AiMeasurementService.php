<?php

declare(strict_types=1);

namespace App\Services\Measurement;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class AiMeasurementService
{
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
     * @return array{success: bool, data?: array<string, array<string, float|null>>, error?: string}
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

            return [
                'success' => true,
                'data' => $this->mapResponse($measurementData),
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
