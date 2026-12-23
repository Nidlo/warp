<?php

declare(strict_types=1);

namespace App\Filament\Pages\Operations;

use App\Services\Fitscan\FitscanService;
use Filament\Pages\Page;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Illuminate\Support\Facades\Auth;

/**
 * Fitscan Celery beat / worker
 * health surface for the Operations panel. Calls fitscan's
 * /api/v1/admin/celery/status; renders worker count, queue depth,
 * active / scheduled tasks, broker reachability. Read-only;
 * super-admin only.
 */
class FitscanCeleryStatusPage extends Page
{
    protected static ?string $navigationIcon = 'heroicon-o-cpu-chip';

    protected static ?string $navigationGroup = 'Operations';

    protected static ?string $navigationLabel = 'Fitscan workers';

    protected static ?int $navigationSort = 30;

    protected static string $view = 'filament.pages.operations.fitscan-celery-status';

    protected static ?string $slug = 'system/fitscan-celery-status';

    public static function canAccess(): bool
    {
        return Auth::user()?->hasRole('super-admin') === true;
    }

    /**
     * @return array<string, mixed>
     */
    public function getStatus(): array
    {
        return app(FitscanService::class)->celeryStatus();
    }

    /**
     * @param  array<string, mixed>  $status
     * @return list<Stat>
     */
    public function getSummaryStats(array $status): array
    {
        $workers = (int) $status['workers_count'];

        return [
            Stat::make('Workers', number_format($workers))
                ->color($workers === 0 ? 'danger' : 'success'),
            Stat::make('Active tasks', number_format((int) $status['active_tasks'])),
            Stat::make('Scheduled tasks', number_format((int) $status['scheduled_tasks'])),
            Stat::make('Queue depth', $status['queue_depth'] === null ? '-' : number_format((int) $status['queue_depth'])),
        ];
    }
}
