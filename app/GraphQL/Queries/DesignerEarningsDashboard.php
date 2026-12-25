<?php

declare(strict_types=1);

namespace App\GraphQL\Queries;

use App\Enums\ExternalPaymentStatus;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Enums\PayoutStatus;
use App\Models\ExternalPayment;
use App\Models\Order;
use App\Models\Payout;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;

/**
 * Designer dashboard earnings panel - the 5-bucket transparency view.
 *
 * Surfaces every source of designer earnings (or unrealised earnings)
 * in mutually-exclusive buckets so the designer can decide which ones
 * count as "their earnings" via toggle chips on the FE. We do NOT
 * collapse this into a single net number on the server because the
 * definition of "earned" is user-policy, not platform-policy.
 *
 * Bucket definitions:
 *  - APP_PAID_OUT         payouts.status = success
 *  - APP_AWAITING_PAYOUT  payouts.status in (wallet_pending, pending, processing, failed)
 *  - OFFLINE_CONFIRMED    external_payments.status = confirmed
 *  - OFFLINE_PENDING      external_payments.status = pending
 *  - UNPAID               order with confirmed_price > (sum of successful
 *                         payments + confirmed externals), status past
 *                         pending and not cancelled / declined / paused.
 */
class DesignerEarningsDashboard
{
    /** @var list<OrderStatus> */
    private const COUNTABLE_ORDER_STATUSES = [
        OrderStatus::Confirmed,
        OrderStatus::FabricReady,
        OrderStatus::Cutting,
        OrderStatus::Sewing,
        OrderStatus::Finishing,
        OrderStatus::Ready,
        OrderStatus::Delivered,
    ];

    /**
     * @return array<string, mixed>
     */
    public function __invoke(): array
    {
        $designerId = Auth::id();
        $thisMonthStart = Carbon::now()->startOfMonth();

        $payouts = Payout::query()
            ->where('designer_id', $designerId)
            ->personal()
            ->orderByDesc('created_at')
            ->get();

        $externals = ExternalPayment::query()
            ->whereHas('order', fn ($q) => $q->where('designer_id', $designerId)->whereNull('organization_id'))
            ->where('status', '!=', ExternalPaymentStatus::Rejected->value)
            ->orderByDesc('created_at')
            ->get();

        $orders = Order::query()
            ->where('designer_id', $designerId)
            ->personal()
            ->whereIn('status', array_map(fn (OrderStatus $s) => $s->value, self::COUNTABLE_ORDER_STATUSES))
            ->whereNotNull('confirmed_price')
            ->with(['payments', 'externalPayments'])
            ->orderByDesc('created_at')
            ->get();

        /** @var Collection<int, array{order: Order, remaining: int}> $unpaidRows */
        $unpaidRows = $orders
            ->map(fn (Order $o) => ['order' => $o, 'remaining' => self::remainingOwed($o)])
            ->filter(fn (array $row) => $row['remaining'] > 0)
            ->values();

        return [
            'buckets' => [
                $this->payoutBucket('APP_PAID_OUT', $payouts, [PayoutStatus::Success], $thisMonthStart),
                $this->payoutBucket('APP_AWAITING_PAYOUT', $payouts, [
                    PayoutStatus::WalletPending,
                    PayoutStatus::Pending,
                    PayoutStatus::Processing,
                    PayoutStatus::Failed,
                ], $thisMonthStart),
                $this->externalBucket('OFFLINE_CONFIRMED', $externals, ExternalPaymentStatus::Confirmed, $thisMonthStart),
                $this->externalBucket('OFFLINE_PENDING', $externals, ExternalPaymentStatus::Pending, $thisMonthStart),
                $this->unpaidBucket($unpaidRows, $thisMonthStart),
            ],
            'recent' => $this->buildRecentFeed($payouts, $externals, $unpaidRows),
        ];
    }

    /**
     * @param  Collection<int, Payout>  $payouts
     * @param  list<PayoutStatus>  $statuses
     * @return array<string, mixed>
     */
    private function payoutBucket(string $bucket, Collection $payouts, array $statuses, Carbon $thisMonthStart): array
    {
        $filtered = $payouts->filter(fn (Payout $p) => in_array($p->status, $statuses, true));

        return [
            'bucket' => $bucket,
            'thisMonth' => self::statsFor(
                $filtered->filter(fn (Payout $p) => $p->created_at !== null && $p->created_at->greaterThanOrEqualTo($thisMonthStart)),
                fn (Payout $p) => (int) $p->net_amount,
            ),
            'allTime' => self::statsFor($filtered, fn (Payout $p) => (int) $p->net_amount),
        ];
    }

    /**
     * @param  Collection<int, ExternalPayment>  $externals
     * @return array<string, mixed>
     */
    private function externalBucket(string $bucket, Collection $externals, ExternalPaymentStatus $status, Carbon $thisMonthStart): array
    {
        $filtered = $externals->filter(fn (ExternalPayment $ep) => $ep->status === $status);

        return [
            'bucket' => $bucket,
            'thisMonth' => self::statsFor(
                $filtered->filter(fn (ExternalPayment $ep) => $ep->created_at !== null && $ep->created_at->greaterThanOrEqualTo($thisMonthStart)),
                fn (ExternalPayment $ep) => (int) $ep->amount,
            ),
            'allTime' => self::statsFor($filtered, fn (ExternalPayment $ep) => (int) $ep->amount),
        ];
    }

    /**
     * @param  Collection<int, array{order: Order, remaining: int}>  $rows
     * @return array<string, mixed>
     */
    private function unpaidBucket(Collection $rows, Carbon $thisMonthStart): array
    {
        return [
            'bucket' => 'UNPAID',
            'thisMonth' => self::statsFor(
                $rows->filter(fn (array $row) => $row['order']->created_at !== null && $row['order']->created_at->greaterThanOrEqualTo($thisMonthStart)),
                fn (array $row) => $row['remaining'],
            ),
            'allTime' => self::statsFor($rows, fn (array $row) => $row['remaining']),
        ];
    }

    /**
     * @param  Collection<int, mixed>  $items
     * @param  callable(mixed): int  $amountOf
     * @return array{count: int, netPesewas: int}
     */
    private static function statsFor(Collection $items, callable $amountOf): array
    {
        return [
            'count' => $items->count(),
            'netPesewas' => (int) $items->sum($amountOf),
        ];
    }

    /**
     * @param  Collection<int, Payout>  $payouts
     * @param  Collection<int, ExternalPayment>  $externals
     * @param  Collection<int, array{order: Order, remaining: int}>  $unpaidRows
     * @return list<array<string, mixed>>
     */
    private function buildRecentFeed(Collection $payouts, Collection $externals, Collection $unpaidRows): array
    {
        $feed = [];

        foreach ($payouts as $p) {
            $sortDate = $p->transferred_at ?? $p->created_at;
            $feed[] = [
                'id' => $p->id,
                'bucket' => $p->status === PayoutStatus::Success ? 'APP_PAID_OUT' : 'APP_AWAITING_PAYOUT',
                'orderId' => $p->order_id,
                'netPesewas' => (int) $p->net_amount,
                'dateIso' => $sortDate,
                'requiresAction' => false,
                '_sort' => $sortDate?->getTimestamp() ?? 0,
            ];
        }

        foreach ($externals as $ep) {
            $feed[] = [
                'id' => $ep->id,
                'bucket' => $ep->status === ExternalPaymentStatus::Confirmed ? 'OFFLINE_CONFIRMED' : 'OFFLINE_PENDING',
                'orderId' => $ep->order_id,
                'netPesewas' => (int) $ep->amount,
                'dateIso' => $ep->created_at,
                'requiresAction' => $ep->status === ExternalPaymentStatus::Pending,
                '_sort' => $ep->created_at?->getTimestamp() ?? 0,
            ];
        }

        foreach ($unpaidRows as $row) {
            $order = $row['order'];
            $feed[] = [
                'id' => $order->id,
                'bucket' => 'UNPAID',
                'orderId' => $order->id,
                'netPesewas' => $row['remaining'],
                'dateIso' => $order->created_at,
                'requiresAction' => false,
                '_sort' => $order->created_at?->getTimestamp() ?? 0,
            ];
        }

        usort($feed, fn (array $a, array $b) => $b['_sort'] <=> $a['_sort']);

        return array_map(static function (array $item): array {
            unset($item['_sort']);

            return $item;
        }, array_slice($feed, 0, 5));
    }

    /**
     * confirmed_price minus successful payments + confirmed external
     * payments, clamped to >= 0.
     */
    private static function remainingOwed(Order $order): int
    {
        if ($order->confirmed_price === null) {
            return 0;
        }

        $paid = (int) $order->payments
            ->where('status', PaymentStatus::Success)
            ->sum('amount');

        $paid += (int) $order->externalPayments
            ->where('status', ExternalPaymentStatus::Confirmed)
            ->sum('amount');

        return max(0, (int) $order->confirmed_price - $paid);
    }
}
