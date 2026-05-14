<?php

declare(strict_types=1);

namespace App\Services\Fitscan;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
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
    public function __construct(
        private readonly FitscanIntegrationSettings $settings,
    ) {}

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
        $base = $this->settings->baseUrl();
        $key = $this->settings->adminApiKey();
        $timeout = (int) config('services.fitscan.timeout', 5);

        if ($base === '' || $key === '') {
            return $this->unreachable('Fitscan URL or admin key not configured.');
        }

        try {
            $response = Http::withHeaders(['X-Admin-API-Key' => $key])
                ->timeout($timeout)
                ->acceptJson()
                ->get($base.'/api/v1/admin/celery/status');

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
            return $this->unreachable($this->bucketException($e, $base, 'celery_status'));
        }
    }

    /**
     * QA-AD-RPT-006 — Trailing-window usage stats: measurements/day,
     * avg + p95 latency, error rate, error breakdown. Returns the
     * sentinel `reachable: false` shape with the error message on any
     * HTTP / network failure so the report page never has to render
     * `null` cells.
     *
     * @return array<string, mixed>
     */
    public function usage(int $days = 30): array
    {
        $base = $this->settings->baseUrl();
        $key = $this->settings->adminApiKey();
        $timeout = (int) config('services.fitscan.timeout', 5);

        if ($base === '' || $key === '') {
            return $this->unreachableUsage('Fitscan URL or admin key not configured.');
        }

        try {
            $response = Http::withHeaders(['X-Admin-API-Key' => $key])
                ->timeout($timeout)
                ->acceptJson()
                ->get($base.'/api/v1/admin/usage', [
                    'days' => max(1, min($days, 365)),
                ]);

            if (! $response->successful()) {
                return $this->unreachableUsage('Fitscan returned HTTP '.$response->status());
            }

            $body = $response->json();

            return [
                'reachable' => true,
                'from' => (string) ($body['from'] ?? ''),
                'until' => (string) ($body['until'] ?? ''),
                'total_measurements' => (int) ($body['total_measurements'] ?? 0),
                'successful_measurements' => (int) ($body['successful_measurements'] ?? 0),
                'error_rate' => (float) ($body['error_rate'] ?? 0.0),
                'avg_latency_ms' => isset($body['avg_latency_ms']) ? (int) $body['avg_latency_ms'] : null,
                'p95_latency_ms' => isset($body['p95_latency_ms']) ? (int) $body['p95_latency_ms'] : null,
                'by_day' => array_values($body['by_day'] ?? []),
                'by_error_kind' => array_values($body['by_error_kind'] ?? []),
                'error' => null,
            ];
        } catch (Throwable $e) {
            return $this->unreachableUsage($this->bucketException($e, $base, 'usage'));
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

    /**
     * @return array<string, mixed>
     */
    private function unreachableUsage(string $error): array
    {
        return [
            'reachable' => false,
            'from' => '',
            'until' => '',
            'total_measurements' => 0,
            'successful_measurements' => 0,
            'error_rate' => 0.0,
            'avg_latency_ms' => null,
            'p95_latency_ms' => null,
            'by_day' => [],
            'by_error_kind' => [],
            'error' => $error,
        ];
    }

    /**
     * S-13 / B-LV-10 — bucket a Throwable into a stable category sentinel
     * so the Filament admin UI never renders raw exception text (path
     * leaks, library version disclosures, etc.). The full exception
     * lands in the structured log for incident triage.
     *
     * Categories are kept short + ops-readable: an admin glancing at the
     * page should see "Connection refused — Fitscan is down or the URL
     * is wrong" rather than `cURL error 7: Failed to connect to ...`.
     */
    private function bucketException(Throwable $e, string $base, string $probe): string
    {
        Log::warning('Fitscan probe failed', [
            'probe' => $probe,
            'base_url' => $base,
            'exception' => $e::class,
            'message' => $e->getMessage(),
        ]);

        if ($e instanceof ConnectionException) {
            return 'Connection refused — Fitscan is unreachable at the configured URL.';
        }

        $message = $e->getMessage();

        return match (true) {
            str_contains($message, 'cURL error 6') => 'DNS resolution failed — check FITSCAN_URL.',
            str_contains($message, 'cURL error 7') => 'Connection refused — Fitscan is down or the URL is wrong.',
            str_contains($message, 'cURL error 28') => 'Request timed out — Fitscan took too long to respond.',
            str_contains($message, 'SSL') => 'TLS handshake failed — verify the certificate at FITSCAN_URL.',
            default => 'Fitscan request failed. See backend logs for the underlying error.',
        };
    }
}
