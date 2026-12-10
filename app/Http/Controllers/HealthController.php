<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Throwable;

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

    /**
     * QA-AD-OPS-006 - Deep health probe for /admin/health. Public endpoint
     * (BetterUptime / UptimeRobot need to hit it without a session) but
     * exposes only binary up/down per subsystem - no schema, no version
     * patch info beyond a short git SHA.
     *
     * Returns 200 even on partial failures (queue down, Reverb down) so the
     * monitor can read the body for granularity. Returns 503 only when DB
     * is fully unreachable, since nothing else works without DB.
     */
    public function deep(): JsonResponse
    {
        $db = $this->checkDb();
        $queue = $this->checkQueue();
        $reverb = $this->checkReverb();

        $payload = [
            'db' => $db,
            'queue' => $queue,
            'reverb' => $reverb,
            'timestamp' => Carbon::now()->toIso8601String(),
            'app_version' => $this->shortGitSha(),
        ];

        $status = $db === 'down' ? 503 : 200;

        return response()
            ->json($payload, $status)
            ->header('Cache-Control', 'no-store, max-age=0');
    }

    private function checkDb(): string
    {
        try {
            DB::connection()->getPdo();
            DB::select('SELECT 1');

            return 'ok';
        } catch (Throwable $e) {
            Log::warning('Health: DB check failed', ['exception' => $e->getMessage()]);

            return 'down';
        }
    }

    private function checkQueue(): string
    {
        try {
            // Queue::size() reaches the configured driver - Redis for prod,
            // sync for testing. >= 0 (incl. 0) means the driver is alive.
            Queue::size();

            return 'ok';
        } catch (Throwable $e) {
            Log::warning('Health: queue check failed', ['exception' => $e->getMessage()]);

            return 'down';
        }
    }

    private function checkReverb(): string
    {
        // Reverb is only configured when REVERB_APP_ID is set; otherwise the
        // realtime path is intentionally inactive (e.g. local dev without WS).
        if (empty(config('broadcasting.connections.reverb.app_id'))) {
            return 'skipped';
        }

        $host = config('broadcasting.connections.reverb.options.host') ?: '127.0.0.1';
        $port = (int) (config('broadcasting.connections.reverb.options.port') ?: 8080);

        try {
            $errno = 0;
            $errstr = '';
            $conn = @fsockopen($host, $port, $errno, $errstr, timeout: 1);

            if ($conn === false) {
                Log::warning('Health: Reverb TCP probe failed', ['host' => $host, 'port' => $port, 'errstr' => $errstr]);

                return 'down';
            }

            fclose($conn);

            return 'ok';
        } catch (Throwable $e) {
            Log::warning('Health: Reverb check threw', ['exception' => $e->getMessage()]);

            return 'down';
        }
    }

    private function shortGitSha(): string
    {
        // Read the deployed SHA from a file written by the deploy script;
        // fall back to a literal "unknown" so the endpoint never hangs on
        // a missing git binary in production containers.
        $shaFile = base_path('.git-sha');

        if (is_file($shaFile)) {
            return trim((string) file_get_contents($shaFile));
        }

        return 'unknown';
    }
}
