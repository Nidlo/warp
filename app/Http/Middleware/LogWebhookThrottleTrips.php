<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * Webhook throttle observer (BE-NIDLO-PAY-WH-05).
 *
 * Catches ThrottleRequestsException from the downstream `throttle:60,1`
 * middleware so we know whether a 429 is an attack, a misconfigured retry
 * storm, or a real burst we need to size up for. Re-throws to preserve the
 * 429 response - purely an observer, never swallows.
 *
 * Stack order: place BEFORE `throttle:60,1` so it can catch the exception
 * thrown from below it on the way back up.
 */
final class LogWebhookThrottleTrips
{
    public function handle(Request $request, Closure $next): Response
    {
        try {
            $response = $next($request);
        } catch (ThrottleRequestsException $e) {
            $this->logTrip($request);
            throw $e;
        }

        // Belt + suspenders: if some upstream layer converted the throttle
        // exception to a response before it reached our catch, we still
        // want the alert.
        if ($response->getStatusCode() === 429) {
            $this->logTrip($request);
        }

        return $response;
    }

    private function logTrip(Request $request): void
    {
        Log::warning('Webhook throttle tripped', [
            'path' => $request->path(),
            'ip' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);
    }
}
