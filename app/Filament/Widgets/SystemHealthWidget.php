<?php

declare(strict_types=1);

namespace App\Filament\Widgets;

use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redis;
use Throwable;

/**
 * AD-NIDLO-DASHBOARD-09 — Surfaces critical-path infra health at a glance:
 * Postgres, Redis, Reverb WebSocket, and the Fitscan ML service. Each check
 * is bounded so a single down dependency cannot stall the dashboard render.
 */
class SystemHealthWidget extends StatsOverviewWidget
{
    protected static ?string $pollingInterval = '30s';

    protected static ?int $sort = 0;

    protected int|string|array $columnSpan = 'full';

    protected function getStats(): array
    {
        $health = Cache::remember('admin.dashboard.system_health', 30, fn (): array => [
            'database' => $this->checkDatabase(),
            'redis' => $this->checkRedis(),
            'reverb' => $this->checkReverb(),
            'fitscan' => $this->checkFitscan(),
        ]);

        return [
            $this->statFor('Database', $health['database']),
            $this->statFor('Redis', $health['redis']),
            $this->statFor('Reverb', $health['reverb']),
            $this->statFor('Fitscan', $health['fitscan']),
        ];
    }

    /**
     * @param  array{ok: bool, detail: string}  $result
     */
    private function statFor(string $label, array $result): Stat
    {
        return Stat::make($label, $result['ok'] ? 'Healthy' : 'Down')
            ->description($result['detail'])
            ->descriptionIcon($result['ok'] ? 'heroicon-m-check-circle' : 'heroicon-m-exclamation-triangle')
            ->color($result['ok'] ? 'success' : 'danger');
    }

    /**
     * @return array{ok: bool, detail: string}
     */
    private function checkDatabase(): array
    {
        try {
            DB::select('select 1');

            return ['ok' => true, 'detail' => 'Postgres reachable'];
        } catch (Throwable $e) {
            Log::warning('SystemHealthWidget: database check failed', ['exception' => $e->getMessage()]);

            return ['ok' => false, 'detail' => 'Connection failed'];
        }
    }

    /**
     * @return array{ok: bool, detail: string}
     */
    private function checkRedis(): array
    {
        try {
            $response = Redis::connection()->ping();

            return ['ok' => $response !== false, 'detail' => 'PING successful'];
        } catch (Throwable $e) {
            Log::warning('SystemHealthWidget: redis check failed', ['exception' => $e->getMessage()]);

            return ['ok' => false, 'detail' => 'PING failed'];
        }
    }

    /**
     * @return array{ok: bool, detail: string}
     */
    private function checkReverb(): array
    {
        $host = config('reverb.servers.reverb.hostname') ?? config('reverb.apps.apps.0.host');
        $port = config('reverb.apps.apps.0.options.port', 8080);

        if ($host === null) {
            return ['ok' => false, 'detail' => 'Reverb host not configured'];
        }

        try {
            $response = Http::timeout(3)->get(sprintf('http://%s:%s/up', $host, $port));

            return ['ok' => $response->successful(), 'detail' => sprintf('HTTP %d', $response->status())];
        } catch (Throwable $e) {
            Log::warning('SystemHealthWidget: reverb check failed', ['exception' => $e->getMessage()]);

            return ['ok' => false, 'detail' => 'Worker unreachable'];
        }
    }

    /**
     * @return array{ok: bool, detail: string}
     */
    private function checkFitscan(): array
    {
        $url = config('services.fitscan.url');

        if (! is_string($url) || $url === '') {
            return ['ok' => false, 'detail' => 'Service URL not configured'];
        }

        try {
            $response = Http::timeout(5)->get(rtrim($url, '/').'/health');

            return ['ok' => $response->successful(), 'detail' => sprintf('HTTP %d', $response->status())];
        } catch (Throwable $e) {
            Log::warning('SystemHealthWidget: fitscan check failed', ['exception' => $e->getMessage()]);

            return ['ok' => false, 'detail' => 'Service unreachable'];
        }
    }
}
