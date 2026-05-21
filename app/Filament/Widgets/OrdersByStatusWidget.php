<?php

declare(strict_types=1);

namespace App\Filament\Widgets;

use App\Enums\OrderStatus;
use App\Models\Order;
use Filament\Widgets\ChartWidget;
use Illuminate\Support\Facades\Cache;

/**
 * AD-NIDLO-DASHBOARD-02: Donut chart of orders by status. Every OrderStatus
 * case appears with its current count so empty states are visible (zero-buckets
 * still render with grey tint), not silently missing.
 */
class OrdersByStatusWidget extends ChartWidget
{
    protected static ?string $heading = 'Orders by status';

    protected static ?int $sort = 6;

    protected int|string|array $columnSpan = 'full';

    protected function getData(): array
    {
        $counts = Cache::remember('admin.dashboard.orders_by_status', 60, fn (): array => Order::query()
            ->selectRaw('status, count(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status')
            ->toArray());

        $labels = [];
        $data = [];
        $colors = [];

        foreach (OrderStatus::cases() as $status) {
            $labels[] = $this->labelFor($status);
            $data[] = (int) ($counts[$status->value] ?? 0);
            $colors[] = $this->colorFor($status);
        }

        return [
            'datasets' => [
                [
                    'label' => 'Orders',
                    'data' => $data,
                    'backgroundColor' => $colors,
                ],
            ],
            'labels' => $labels,
        ];
    }

    protected function getType(): string
    {
        return 'doughnut';
    }

    private function labelFor(OrderStatus $status): string
    {
        return match ($status) {
            OrderStatus::Pending => 'Pending',
            OrderStatus::Confirmed => 'Confirmed',
            OrderStatus::FabricReady => 'Fabric ready',
            OrderStatus::Cutting => 'Cutting',
            OrderStatus::Sewing => 'Sewing',
            OrderStatus::Finishing => 'Finishing',
            OrderStatus::Ready => 'Ready',
            OrderStatus::Delivered => 'Delivered',
            OrderStatus::Cancelled => 'Cancelled',
            OrderStatus::Declined => 'Declined',
            OrderStatus::Paused => 'Paused',
        };
    }

    private function colorFor(OrderStatus $status): string
    {
        return match ($status) {
            OrderStatus::Pending => '#94a3b8',
            OrderStatus::Confirmed => '#3b82f6',
            OrderStatus::FabricReady => '#8b5cf6',
            OrderStatus::Cutting => '#a855f7',
            OrderStatus::Sewing => '#d946ef',
            OrderStatus::Finishing => '#ec4899',
            OrderStatus::Ready => '#f59e0b',
            OrderStatus::Delivered => '#22c55e',
            OrderStatus::Cancelled => '#ef4444',
            OrderStatus::Declined => '#dc2626',
            OrderStatus::Paused => '#64748b',
        };
    }
}
