<?php

declare(strict_types=1);

namespace App\GraphQL\Mutations;

use App\Models\Measurement;
use App\Services\Measurement\MeasurementService;
use Illuminate\Support\Facades\Auth;

final readonly class CreateMeasurement
{
    public function __construct(
        private MeasurementService $measurementService,
    ) {}

    /**
     * @param  array{input: array{label: string, unit?: string, data: array, source?: string, landmarks?: array, photoUrl?: string, photoPublicId?: string, photoDisk?: string}}  $args
     */
    public function __invoke(mixed $root, array $args): Measurement
    {
        $input = $args['input'];

        return $this->measurementService->create(
            user: Auth::user(),
            label: $input['label'],
            unit: $input['unit'] ?? 'cm',
            data: $input['data'],
            source: $input['source'] ?? 'manual',
            landmarks: $input['landmarks'] ?? null,
            photoUrl: $input['photoUrl'] ?? null,
            photoPublicId: $input['photoPublicId'] ?? null,
            photoDisk: $input['photoDisk'] ?? null,
        );
    }
}
