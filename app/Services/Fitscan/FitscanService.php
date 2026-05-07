<?php

declare(strict_types=1);

namespace App\Services\Fitscan;

use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * QA-AD-OPS-010 / FS-NIDLO-OPS-01 — Thin HTTP client for the Fitscan
 * service's admin-only operational endpoints. Returns a normalised
 * shape so the Filament page never has to handle a raw network failure
 * — the contract is "always returns an array; check `reachable` to
 * know if the data is live or sentinel-defaults".
 */
class FitscanService
{
    /**
     * Probe the Fitscan Celery health endpoint. Returns:
     *   reachable:        bool  — true when the HTTP round-trip succeeded
     *   workers_count:    int
     *   workers_names:    string[]
     *   queue_depth:      ?int (null when broker unreachable on the FS side)
     *   active_tasks:     int
     *   scheduled_tasks:  int
     *   broker_reachable: bool
     *   checked_at:       ?string ISO-8601 (null when our request never landed)
     *   error:            ?string short message when reachable=false
     *
     * @return array<string, mixed>
     */
    public function celeryStatus(): array
    {
        $base = (string) config('services.fitscan.url');
        $key = (string) config('services.fitscan.admin_api_key');
        $timeout = (int) config('services.fitscan.timeout', 5);

        if ($base === '' || $key === '') {
            return $this->unreachable('Fitscan URL or admin key not configured.');
        }

        try {
            $response = Http::withHeaders(['X-Admin-API-Key' => $key])
                ->timeout($timeout)
                ->acceptJson()
                ->get(rtrim($base, '/').'/api/v1/admin/celery/status');

            if (! $response->successful()) {
                return $this->unreachable('Fitscan returned HTTP '.$response->status());
            }

            $body = $response->json();

            return [
                'reachable' => true,
                'workers_count' => (int) ($body['workers']['count'] ?? 0),
                'workers_names' => array_values(array_map('strval', $body['workers']['names'] ?? [])),
                'queue_depth' => isset($body['queue']['depth']) ? (int) $body['queue']['depth'] : null,
                'active_tasks' => (int) ($body['active_tasks'] ?? 0),
                'scheduled_tasks' => (int) ($body['scheduled_tasks'] ?? 0),
                'broker_reachable' => (bool) ($body['broker_reachable'] ?? false),
                'checked_at' => isset($body['checked_at']) ? (string) $body['checked_at'] : null,
                'error' => null,
            ];
        } catch (Throwable $e) {
            return $this->unreachable($e->getMessage());
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function unreachable(string $error): array
    {
        return [
            'reachable' => false,
            'workers_count' => 0,
            'workers_names' => [],
            'queue_depth' => null,
            'active_tasks' => 0,
            'scheduled_tasks' => 0,
            'broker_reachable' => false,
            'checked_at' => null,
            'error' => $error,
        ];
    }
}
