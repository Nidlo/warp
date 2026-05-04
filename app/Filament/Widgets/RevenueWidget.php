<?php

declare(strict_types=1);

namespace App\Filament\Widgets;

use App\Enums\PaymentStatus;
use App\Enums\PayoutStatus;
use App\Models\Payment;
use App\Models\Payout;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Illuminate\Support\Facades\Cache;

/**
 * AD-NIDLO-DASHBOARD-03 — Gross revenue, platform fees collected, and net
 * payouts disbursed for today / 7d / 30d. All amounts stored as pesewas
 * integers (1 GHS = 100 pesewas) and rendered with `formatGhs()` only at the
 * UI boundary.
 */
class RevenueWidget extends StatsOverviewWidget
{
    protected static ?int $sort = 3;

    protected int|string|array $columnSpan = 'full';

    protected function getStats(): array
    {
        $stats = Cache::remember('admin.dashboard.revenue', 300, function (): array {
            $startOfToday = now()->startOfDay();
            $startOf7d = now()->subDays(7);
            $startOf30d = now()->subDays(30);

            return [
                'gross_today' => $this->grossSince($startOfToday),
                'gross_7d' => $this->grossSince($startOf7d),
                'gross_30d' => $this->grossSince($startOf30d),
                'fees_30d' => $this->feesSince($startOf30d),
                'payouts_30d' => $this->payoutsSince($startOf30d),
            ];
        });

        return [
            Stat::make('Gross today', $this->formatGhs($stats['gross_today']))
                ->description('All successful payments since midnight')
                ->color('primary'),
            Stat::make('Gross 7d', $this->formatGhs($stats['gross_7d']))
                ->description('Successful payments past week')
                ->color('info'),
            Stat::make('Gross 30d', $this->formatGhs($stats['gross_30d']))
                ->description('Successful payments past month')
                ->color('success'),
            Stat::make('Fees 30d', $this->formatGhs($stats['fees_30d']))
                ->description('Platform fees collected past month')
                ->color('warning'),
            Stat::make('Net payouts 30d', $this->formatGhs($stats['payouts_30d']))
                ->description('Designer payouts disbursed past month')
                ->color('gray'),
        ];
    }

    private function grossSince(\DateTimeInterface $since): int
    {
        return (int) Payment::query()
            ->where('status', PaymentStatus::Success)
            ->where('paid_at', '>=', $since)
            ->sum('amount');
    }

    private function feesSince(\DateTimeInterface $since): int
    {
        return (int) Payout::query()
            ->where('status', PayoutStatus::Success)
            ->where('transferred_at', '>=', $since)
            ->sum('platform_fee');
    }

    private function payoutsSince(\DateTimeInterface $since): int
    {
        return (int) Payout::query()
            ->where('status', PayoutStatus::Success)
            ->where('transferred_at', '>=', $since)
            ->sum('net_amount');
    }

    private function formatGhs(int $pesewas): string
    {
        return 'GHS '.number_format($pesewas / 100, 2);
    }
}
