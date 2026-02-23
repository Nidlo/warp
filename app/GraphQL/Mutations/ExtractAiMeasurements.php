<?php

declare(strict_types=1);

namespace App\GraphQL\Mutations;

use App\Services\Measurement\AiMeasurementService;
use Illuminate\Validation\ValidationException;

final readonly class ExtractAiMeasurements
{
    public function __construct(
        private AiMeasurementService $aiService,
    ) {}

    /**
     * @param  array{frontImage: \Illuminate\Http\UploadedFile, sideImage?: \Illuminate\Http\UploadedFile, heightCm?: float}  $args
     * @return array<string, mixed>
     */
    public function __invoke(mixed $root, array $args): array
    {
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

        return $result['data'];
    }
}
