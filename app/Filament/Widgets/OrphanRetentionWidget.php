<?php

declare(strict_types=1);

namespace App\Filament\Widgets;

use App\Models\Measurement;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;

/**
 * Walk-in measurement retention monitor. Surfaces three rolling counts
 * so support can keep an eye on the orphan pipeline before the daily
 * `measurements:reap-unclaimed-orphans` scheduler sweep:
 *
 *   - Pending total                     - every unclaimed parked row
 *   - Approaching retention (<= lead d)  - about to be reminded / reaped
 *   - Past retention (next reap target) - should drain to 0 daily; a
 *                                          non-zero number means the
 *                                          scheduler isn't running
 *
 * Cached 60s - these numbers don't need to be real-time and the dashboard
 * loads three widgets in parallel.
 *
 * Visible to admins with `user.view` (same gate as the MeasurementResource
 * - moderators / finance shouldn't see body-data counts).
 */
class OrphanRetentionWidget extends StatsOverviewWidget
{
    protected static ?int $sort = 11;

    public static function canView(): bool
    {
        return Auth::user()?->can('user.view') === true;
    }

    protected function getStats(): array
    {
        $stats = Cache::remember('admin.dashboard.orphan_retention', 60, function (): array {
            $retentionDays = (int) config('measurements.orphan_retention_days', 90);
            $leadDays = (int) config('measurements.reminder_lead_days', 15);

            $approachingFrom = now()->subDays(max(1, $retentionDays - $leadDays));
            $reapCutoff = now()->subDays($retentionDays);

            $pendingTotal = Measurement::query()->pending()->count();

            $approaching = Measurement::query()
                ->pending()
                ->where('created_at', '<=', $approachingFrom)
                ->where('created_at', '>', $reapCutoff)
                ->count();

            $pastRetention = Measurement::query()
                ->pending()
                ->where('created_at', '<=', $reapCutoff)
                ->count();

            return [
                'pending_total' => $pendingTotal,
                'approaching' => $approaching,
                'past_retention' => $pastRetention,
                'lead_days' => $leadDays,
                'retention_days' => $retentionDays,
            ];
        });

        return [
            Stat::make('Pending walk-in measurements', number_format((int) $stats['pending_total']))
                ->description('Awaiting claim via signup')
                ->color('info'),
            Stat::make('Approaching retention', number_format((int) $stats['approaching']))
                ->description("Within {$stats['lead_days']} days of the {$stats['retention_days']}-day cutoff")
                ->color($stats['approaching'] > 0 ? 'warning' : 'gray'),
            Stat::make('Past retention (next reap)', number_format((int) $stats['past_retention']))
                ->description($stats['past_retention'] > 0
                    ? 'Daily reaper will sweep these at 04:30'
                    : 'Reaper kept up. Clean slate.')
                ->color($stats['past_retention'] > 0 ? 'danger' : 'success'),
        ];
    }
}
