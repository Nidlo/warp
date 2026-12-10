<?php

declare(strict_types=1);

namespace App\Filament\Widgets;

use App\Models\User;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Illuminate\Support\Facades\Cache;

/**
 * AD-NIDLO-DASHBOARD-01 - DAU / WAU / MAU plus total user count.
 * Activity is derived from `users.last_active_at`, which the auth flow
 * keeps fresh on every request. Cached 5 minutes to keep the dashboard snappy.
 */
class ActiveUsersWidget extends StatsOverviewWidget
{
    protected static ?int $sort = 1;

    protected function getStats(): array
    {
        $stats = Cache::remember('admin.dashboard.active_users', 300, fn (): array => [
            'dau' => User::query()->whereNotNull('last_active_at')->where('last_active_at', '>=', now()->subDay())->count(),
            'wau' => User::query()->whereNotNull('last_active_at')->where('last_active_at', '>=', now()->subWeek())->count(),
            'mau' => User::query()->whereNotNull('last_active_at')->where('last_active_at', '>=', now()->subMonth())->count(),
            'total' => User::query()->count(),
        ]);

        return [
            Stat::make('Daily active', number_format($stats['dau']))
                ->description('Last 24 hours')
                ->color('success'),
            Stat::make('Weekly active', number_format($stats['wau']))
                ->description('Last 7 days')
                ->color('info'),
            Stat::make('Monthly active', number_format($stats['mau']))
                ->description('Last 30 days')
                ->color('primary'),
            Stat::make('Total users', number_format($stats['total']))
                ->description('All-time signups')
                ->color('gray'),
        ];
    }
}
