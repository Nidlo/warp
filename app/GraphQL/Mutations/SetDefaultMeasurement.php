<?php

declare(strict_types=1);

namespace App\GraphQL\Mutations;

use App\Models\Measurement;
use App\Services\Measurement\MeasurementService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

final readonly class SetDefaultMeasurement
{
    public function __construct(
        private MeasurementService $measurementService,
    ) {}

    /**
     * @param  array{id: string}  $args
     */
    public function __invoke(mixed $root, array $args): Measurement
    {
        $measurement = Measurement::findOrFail($args['id']);

        if ($measurement->user_id !== Auth::id()) {
            throw ValidationException::withMessages([
                'id' => ['You do not own this measurement profile.'],
            ]);
        }

        return $this->measurementService->setDefault($measurement);
    }
}
