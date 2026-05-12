<?php

declare(strict_types=1);

namespace App\GraphQL\Mutations;

use App\Services\Measurement\AiMeasurementService;
use App\Services\Media\MediaValidator;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

final readonly class ExtractAiMeasurements
{
    public function __construct(
        private AiMeasurementService $aiService,
        private MediaValidator $validator,
    ) {}

    /**
     * @param  array{frontImage: \Illuminate\Http\UploadedFile, sideImage?: \Illuminate\Http\UploadedFile, heightCm?: float}  $args
     * @return array<string, mixed>
     */
    public function __invoke(mixed $root, array $args): array
    {
        // Validate before paying the Fitscan inference cost — a hostile
        // upload should bounce here, not after the model spins up.
        $this->validator->validateImage($args['frontImage'], 'frontImage');
        if (isset($args['sideImage'])) {
            $this->validator->validateImage($args['sideImage'], 'sideImage');
        }

        // Fitscan needs either height_cm or reference_object_cm to convert
        // pixel distances to centimetres. We only ship the former, so make
        // it a hard requirement here — surfacing a friendly validation
        // error beats waiting for the upstream 422 to bubble up.
        if (! isset($args['heightCm'])) {
            throw ValidationException::withMessages([
                'heightCm' => ['Please enter your height in cm so we can scale the measurements.'],
            ]);
        }

        $result = $this->aiService->extractMeasurements(
            frontImage: $args['frontImage'],
            sideImage: $args['sideImage'] ?? null,
            heightCm: (float) $args['heightCm'],
            // Opaque per-user token — Fitscan only uses it as the Claude
            // validation consent + correlation id. Authenticated via
            // `@guard`, so `Auth::id()` is non-null at this point.
            subjectId: (string) Auth::id(),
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
