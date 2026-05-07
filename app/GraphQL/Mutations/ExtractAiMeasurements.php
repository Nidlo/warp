<?php

declare(strict_types=1);

namespace App\GraphQL\Mutations;

use App\Services\Measurement\AiMeasurementService;
use App\Services\Media\MediaValidator;
use Illuminate\Validation\ValidationException;

final readonly class ExtractAiMeasurements
{
    public function __construct(
        private AiMeasurementService $aiService,
        private MediaValidator $validator,
    ) {}

    /**
     * @param  array{frontImage: \Illuminate\Http\UploadedFile, sideImage?: \Illuminate\Http\UploadedFile, heightCm?: float}  $args
     * @return array{data: array<string, mixed>, landmarks: array<string, array<string, float>>|null}
     */
    public function __invoke(mixed $root, array $args): array
    {
        // Validate before paying the Fitscan inference cost — a hostile
        // upload should bounce here, not after the model spins up.
        $this->validator->validateImage($args['frontImage'], 'frontImage');
        if (isset($args['sideImage'])) {
            $this->validator->validateImage($args['sideImage'], 'sideImage');
        }

        $result = $this->aiService->extractMeasurements(
            frontImage: $args['frontImage'],
            sideImage: $args['sideImage'] ?? null,
            heightCm: isset($args['heightCm']) ? (float) $args['heightCm'] : null,
        );

        if (! $result['success']) {
            throw ValidationException::withMessages([
                'ai' => [$result['error']],
            ]);
        }

        return [
            'data' => $result['data'],
            'landmarks' => $result['landmarks'] ?? null,
            'photoUrl' => $result['photo_url'] ?? null,
            'photoPublicId' => $result['photo_public_id'] ?? null,
            'photoDisk' => $result['photo_disk'] ?? null,
            'degradedModes' => $result['degraded_modes'] ?? [],
        ];
    }
}
