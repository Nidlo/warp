<?php

declare(strict_types=1);

namespace App\Filament\Widgets;

use App\Models\DesignerProfile;
use App\Models\Order;
use App\Models\User;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Illuminate\Support\Facades\Cache;

/**
 * AD-NIDLO-DASHBOARD-11 - Private-beta KPI card. Shows total verified vs
 * pending designers, total clients, and orders this week with a delta vs
 * the previous week so leadership can eyeball growth at a glance.
 */
class BetaCohortWidget extends StatsOverviewWidget
{
    protected static ?int $sort = 2;

    protected function getStats(): array
    {
        $stats = Cache::remember('admin.dashboard.beta_cohort', 300, function (): array {
            $weekStart = now()->startOfWeek();
            $previousWeekStart = now()->subWeek()->startOfWeek();
            $previousWeekEnd = now()->subWeek()->endOfWeek();

            return [
                'verified_designers' => DesignerProfile::query()->whereHas('user', fn ($q) => $q->where('is_verified', true))->count(),
                'pending_designers' => DesignerProfile::query()->whereHas('user', fn ($q) => $q->where('is_verified', false))->count(),
                'total_clients' => User::query()->whereDoesntHave('designerProfile')->count(),
                'orders_this_week' => Order::query()->where('created_at', '>=', $weekStart)->count(),
                'orders_last_week' => Order::query()->whereBetween('created_at', [$previousWeekStart, $previousWeekEnd])->count(),
            ];
        });

        $delta = $stats['orders_this_week'] - $stats['orders_last_week'];
        $deltaIcon = $delta >= 0 ? 'heroicon-m-arrow-trending-up' : 'heroicon-m-arrow-trending-down';
        $deltaColor = $delta >= 0 ? 'success' : 'danger';
        $deltaLabel = $delta >= 0 ? "+{$delta} vs last week" : "{$delta} vs last week";

        return [
            Stat::make('Verified designers', number_format($stats['verified_designers']))
                ->description($stats['pending_designers'].' pending verification')
                ->color('success'),
            Stat::make('Clients', number_format($stats['total_clients']))
                ->description('Users without a designer profile')
                ->color('info'),
            Stat::make('Orders this week', number_format($stats['orders_this_week']))
                ->description($deltaLabel)
                ->descriptionIcon($deltaIcon)
                ->color($deltaColor),
        ];
    }
}
