<?php

declare(strict_types=1);

namespace App\GraphQL\Mutations;

use App\Models\Measurement;
use App\Services\Measurement\MeasurementService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

final readonly class UpdateMeasurement
{
    public function __construct(
        private MeasurementService $measurementService,
    ) {}

    /**
     * @param  array{id: string, input: array{label?: string, unit?: string, data?: array, landmarks?: array<string, array{x: float, y: float, visibility: float}>}}  $args
     */
    public function __invoke(mixed $root, array $args): Measurement
    {
        $measurement = Measurement::findOrFail($args['id']);

        if ($measurement->user_id !== Auth::id()) {
            throw ValidationException::withMessages([
                'id' => ['You do not own this measurement profile.'],
            ]);
        }

        return $this->measurementService->update($measurement, $args['input']);
    }
}
