<?php

declare(strict_types=1);

namespace App\Filament\Widgets;

use App\Enums\DocumentStatus;
use App\Models\VerificationDocument;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Illuminate\Support\Facades\Cache;

/**
 * AD-NIDLO-DASHBOARD-05 — Verification backlog. Pending count drives an
 * SLA-style alert: above 50 the tile turns red so support can drain the
 * queue before designers churn waiting for approval.
 */
class VerificationQueueWidget extends StatsOverviewWidget
{
    private const ALERT_THRESHOLD = 50;

    protected static ?int $sort = 5;

    protected function getStats(): array
    {
        $stats = Cache::remember('admin.dashboard.verification_queue', 60, fn (): array => [
            'pending' => VerificationDocument::query()->where('status', DocumentStatus::Pending)->count(),
            'oldest_days' => $this->oldestPendingAgeDays(),
            'approved_today' => VerificationDocument::query()
                ->where('status', DocumentStatus::Approved)
                ->where('updated_at', '>=', now()->startOfDay())
                ->count(),
        ]);

        $pending = (int) $stats['pending'];
        $isAlerting = $pending > self::ALERT_THRESHOLD;

        return [
            Stat::make('Pending review', number_format($pending))
                ->description($isAlerting ? 'Above SLA threshold ('.self::ALERT_THRESHOLD.')' : 'Within SLA')
                ->descriptionIcon($isAlerting ? 'heroicon-m-exclamation-triangle' : 'heroicon-m-check-circle')
                ->color($isAlerting ? 'danger' : 'success'),
            Stat::make('Oldest pending', $stats['oldest_days'] !== null ? $stats['oldest_days'].'d' : '—')
                ->description($stats['oldest_days'] !== null ? 'Days waiting in queue' : 'Queue empty')
                ->color(($stats['oldest_days'] ?? 0) > 3 ? 'warning' : 'info'),
            Stat::make('Approved today', number_format((int) $stats['approved_today']))
                ->description('Reviewed since midnight')
                ->color('success'),
        ];
    }

    private function oldestPendingAgeDays(): ?int
    {
        $oldest = VerificationDocument::query()
            ->where('status', DocumentStatus::Pending)
            ->oldest('created_at')
            ->value('created_at');

        return $oldest === null ? null : (int) now()->diffInDays($oldest, true);
    }
}
