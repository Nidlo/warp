<?php

declare(strict_types=1);

namespace App\GraphQL\Queries;

use App\Models\MeasurementScanJob as ScanJob;
use Illuminate\Support\Facades\Auth;

/**
 * Reads a single scan job. The FE polls this every ~3s while
 * `status in (queued, running)`; on terminal status it picks up the
 * result and the polling loop unsubscribes.
 *
 * Returns null (not a 4xx) when:
 *   - The job ID doesn't exist (GC swept it)
 *   - The job belongs to another user (don't disclose membership)
 *
 * The FE treats null as "scan dropped — restart from upload step".
 */
final readonly class MeasurementScanJob
{
    /**
     * @param  array{id: string}  $args
     */
    public function __invoke(mixed $root, array $args): ?ScanJob
    {
        return ScanJob::query()
            ->where('id', $args['id'])
            ->where('user_id', Auth::id())
            ->first();
    }
}
