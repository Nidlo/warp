<?php

declare(strict_types=1);

namespace App\GraphQL\Queries;

use App\Services\Measurement\MeasurementService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;

final readonly class MyMeasurements
{
    public function __construct(
        private MeasurementService $measurementService,
    ) {}

    /**
     * @return Collection<int, \App\Models\Measurement>
     */
    public function __invoke(): Collection
    {
        return $this->measurementService->list(Auth::user());
    }
}
