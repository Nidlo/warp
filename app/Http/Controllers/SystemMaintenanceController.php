<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Services\MaintenanceModeService;
use Illuminate\Http\JsonResponse;

/**
 * QA-AD-OPS-011 - Public read of the maintenance flag. Unauthenticated;
 * the PWA polls this on each app load (and a periodic heartbeat) to
 * decide whether to render the "Nidlo is briefly offline" banner.
 *
 * Cache headers tell intermediaries not to cache the response - a stale
 * "active=false" cached during an outage would defeat the whole point.
 */
final class SystemMaintenanceController extends Controller
{
    public function __invoke(MaintenanceModeService $service): JsonResponse
    {
        return response()
            ->json($service->status())
            ->header('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0');
    }
}
