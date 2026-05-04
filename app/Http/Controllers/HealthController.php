<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;

final class HealthController extends Controller
{
    /**
     * Lightweight liveness probe for load-balancers + uptime monitors.
     *
     * Intentionally minimal: no app name (avoid leaking brand to scanners),
     * no version (avoid disclosing patch level), no DB / Redis ping (a
     * separate `/up/deep` endpoint can do that without coupling LB probes
     * to dependency health). Webserver should be configured to exclude
     * this path from access logs (BE-M18).
     */
    public function __invoke(): JsonResponse
    {
        return response()->json(['status' => 'ok']);
    }
}
