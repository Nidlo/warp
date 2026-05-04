<?php

declare(strict_types=1);

namespace App\Filament\Widgets;

use App\Enums\PayoutStatus;
use App\Models\Payout;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Illuminate\Support\Facades\Cache;

/**
 * AD-NIDLO-DASHBOARD-04 — Payout-pipeline health. Counts every PayoutStatus
 * so finance can spot stuck transfers before designers complain. Wallet-pending
 * is the most actionable bucket — those need the designer to add a wallet
 * before the auto-refund cron (every 4h) reverses the deposit.
 */
class PayoutsHealthWidget extends StatsOverviewWidget
{
    protected static ?int $sort = 4;

    protected function getStats(): array
    {
        $counts = Cache::remember('admin.dashboard.payouts_health', 60, fn (): array => Payout::query()
            ->selectRaw('status, count(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status')
            ->toArray());

        $get = static fn (PayoutStatus $status): int => (int) ($counts[$status->value] ?? 0);

        $failed = $get(PayoutStatus::Failed);
        $walletPending = $get(PayoutStatus::WalletPending);

        return [
            Stat::make('Successful', number_format($get(PayoutStatus::Success)))
                ->description('Disbursed to designers')
                ->color('success'),
            Stat::make('Processing', number_format($get(PayoutStatus::Processing)))
                ->description('In flight at gateway')
                ->color('info'),
            Stat::make('Pending', number_format($get(PayoutStatus::Pending)))
                ->description('Queued for transfer')
                ->color('gray'),
            Stat::make('Wallet pending', number_format($walletPending))
                ->description('Designer has no wallet on file')
                ->color($walletPending > 0 ? 'warning' : 'gray'),
            Stat::make('Failed', number_format($failed))
                ->description('Needs investigation')
                ->color($failed > 0 ? 'danger' : 'gray'),
        ];
    }
}
