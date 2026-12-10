<?php

declare(strict_types=1);

namespace App\GraphQL\Types;

use App\Enums\ScanJobStatus;
use App\Models\MeasurementScanJob;

/**
 * Computed fields on `MeasurementScanJob`.
 *
 * `result` exposes the persisted `result_data` JSON shaped as
 * `ExtractAiMeasurementsResult`. The JSON is null until the worker
 * stamps `status='completed'`; surfacing null in any other state keeps
 * the FE pipeline simple - "if result is null, keep polling".
 */
final readonly class MeasurementScanJobField
{
    /**
     * The model casts `status` to `ScanJobStatus`. Lighthouse's default
     * attribute resolver would hand the enum object straight to GraphQL,
     * which then fails to coerce it to `String!`. Unwrap the value here.
     */
    public function status(MeasurementScanJob $job): string
    {
        return $job->status->value;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function result(MeasurementScanJob $job): ?array
    {
        if ($job->status !== ScanJobStatus::Completed) {
            return null;
        }

        // Already shaped by `RunAiMeasurementScan::shapeResult` to match
        // the GraphQL type field-by-field. Lighthouse maps the dict
        // straight onto the ExtractAiMeasurementsResult type definition.
        return $job->result_data;
    }
}
