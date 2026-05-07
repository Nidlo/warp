<?php

declare(strict_types=1);

namespace App\GraphQL\Mutations;

use App\Models\Measurement;
use App\Services\Measurement\MeasurementService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

final readonly class ApplyMeasurementRescan
{
    public function __construct(
        private MeasurementService $measurementService,
    ) {}

    /**
     * @param  array{
     *     id: string,
     *     input: array{
     *         data: array<string, mixed>,
     *         unit?: string,
     *         confirmedFields?: array<int, array{section: string, field: string}>
     *     }
     * }  $args
     * @return array<string, mixed>
     */
    public function __invoke(mixed $root, array $args): array
    {
        $measurement = Measurement::findOrFail($args['id']);

        if ($measurement->user_id !== Auth::id()) {
            throw ValidationException::withMessages([
                'id' => ['You do not own this measurement profile.'],
            ]);
        }

        $input = $args['input'];

        return $this->measurementService->applyRescan(
            measurement: $measurement,
            proposedData: $input['data'],
            unit: $input['unit'] ?? $measurement->unit,
            confirmedFields: $input['confirmedFields'] ?? [],
        );
    }
}
