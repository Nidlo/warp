<?php

declare(strict_types=1);

namespace App\Services\Atelier;

use App\Enums\AtelierFinanceList;
use App\Enums\AtelierPermission;
use App\Enums\ExternalPaymentStatus;
use App\Enums\PaymentStatus;
use App\Enums\PayoutStatus;
use App\Models\ExternalPayment;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Organization;
use App\Models\Payment;
use App\Models\Payout;
use App\Models\User;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use GraphQL\Error\Error;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * The money that moved on an atelier's orders over a date range, read from
 * payments, payouts and cost books. A total and its entries come from the
 * same query, so they always agree. Amounts are integer pesewas.
 */
class AtelierFinanceService
{
    public const NO_ACCESS = "You don't have access to finance for this atelier";

    public const BAD_RANGE = 'Pick a range of up to a year';

    public const PER_PAGE = 20;

    private const MAX_DAYS = 366;

    /**
     * One total per list, always all of them.
     *
     * @return list<array{list: string, count: int, totalPesewas: int}>
     */
    public function totals(Organization $atelier, User $viewer, CarbonInterface $from, CarbonInterface $to): array
    {
        $range = $this->authorizedRange($atelier, $viewer, $from, $to);

        return array_map(function (AtelierFinanceList $list) use ($atelier, $range): array {
            $query = $this->query($list, $atelier, $range);

            return [
                'list' => $list->value,
                'count' => $query->count(),
                'totalPesewas' => $this->total($list, $query),
            ];
        }, AtelierFinanceList::cases());
    }

    /**
     * A page of the entries behind one total, newest first.
     *
     * @return array{entries: list<array<string, mixed>>, hasMore: bool}
     */
    public function entries(
        Organization $atelier,
        User $viewer,
        CarbonInterface $from,
        CarbonInterface $to,
        AtelierFinanceList $list,
        int $page = 1,
    ): array {
        $range = $this->authorizedRange($atelier, $viewer, $from, $to);

        $rows = $this->query($list, $atelier, $range)
            ->orderByDesc($list->dateColumn())
            ->orderByDesc('id')
            ->offset((max(1, $page) - 1) * self::PER_PAGE)
            ->limit(self::PER_PAGE + 1)
            ->get();
        $shown = $rows->take(self::PER_PAGE);
        $orders = Order::withTrashed()
            ->whereIn('id', $shown->pluck('order_id'))
            ->get(['id', 'blueprint'])
            ->keyBy('id');

        $entries = [];
        foreach ($shown as $row) {
            $entries[] = $this->entry($list, $row, $orders->get($row->getAttribute('order_id')));
        }

        return ['entries' => $entries, 'hasMore' => $rows->count() > self::PER_PAGE];
    }

    /**
     * Both days count in full.
     *
     * @return array{CarbonImmutable, CarbonImmutable}
     */
    private function authorizedRange(Organization $atelier, User $viewer, CarbonInterface $from, CarbonInterface $to): array
    {
        if (! $atelier->allows($viewer, AtelierPermission::ManageFinance)) {
            throw new Error(self::NO_ACCESS);
        }

        $start = CarbonImmutable::instance($from)->startOfDay();
        $end = CarbonImmutable::instance($to)->endOfDay();
        if ($start->gt($end) || $start->diffInDays($end) > self::MAX_DAYS) {
            throw new Error(self::BAD_RANGE);
        }

        return [$start, $end];
    }

    /**
     * Deleted orders stay in, because their money still moved.
     *
     * @param  array{CarbonImmutable, CarbonImmutable}  $range
     * @return Builder<covariant Model>
     */
    private function query(AtelierFinanceList $list, Organization $atelier, array $range): Builder
    {
        $query = match ($list) {
            AtelierFinanceList::Payments => Payment::query()
                ->whereIn('status', [PaymentStatus::Success->value, PaymentStatus::Refunded->value]),
            AtelierFinanceList::Offline => ExternalPayment::query()
                ->where('status', ExternalPaymentStatus::Confirmed->value),
            AtelierFinanceList::Refunds => Payment::query()
                ->where('status', PaymentStatus::Refunded->value),
            AtelierFinanceList::PaidOut => Payout::query()
                ->where('status', PayoutStatus::Success->value),
            AtelierFinanceList::PayoutsWaiting => Payout::query()
                ->whereNotIn('status', [PayoutStatus::Success->value, PayoutStatus::Refunded->value]),
            AtelierFinanceList::Costs => OrderItem::query()
                ->where('is_purchased', true),
        };

        return $query
            ->whereIn('order_id', Order::withTrashed()->where('organization_id', $atelier->id)->select('id'))
            ->whereBetween($list->dateColumn(), $range);
    }

    /** @param  Builder<covariant Model>  $query */
    private function total(AtelierFinanceList $list, Builder $query): int
    {
        return (int) match ($list) {
            AtelierFinanceList::Payments, AtelierFinanceList::Offline => $query->sum('amount'),
            AtelierFinanceList::PaidOut, AtelierFinanceList::PayoutsWaiting => $query->sum('net_amount'),
            AtelierFinanceList::Refunds => $query->get(['id', 'amount', 'metadata'])->sum(fn (Model $row): int => $this->amount($list, $row)),
            AtelierFinanceList::Costs => $query->get(['id', 'unit_cost', 'quantity'])->sum(fn (Model $row): int => $this->amount($list, $row)),
        };
    }

    /**
     * What a row adds to its list's total. A refund can include the gateway
     * surcharge the client paid on top; only the order's part is counted.
     */
    private function amount(AtelierFinanceList $list, Model $row): int
    {
        return (int) match ($list) {
            AtelierFinanceList::Payments, AtelierFinanceList::Offline => $row->getAttribute('amount'),
            AtelierFinanceList::PaidOut, AtelierFinanceList::PayoutsWaiting => $row->getAttribute('net_amount'),
            AtelierFinanceList::Refunds => min(
                $row->getAttribute('amount'),
                $row->getAttribute('metadata')['refunded_amount_pesewas'] ?? $row->getAttribute('amount'),
            ),
            AtelierFinanceList::Costs => $row->getAttribute('total_cost'),
        };
    }

    /** @return array<string, mixed> */
    private function entry(AtelierFinanceList $list, Model $row, ?Order $order): array
    {
        $garment = str_replace('_', ' ', (string) ($order->blueprint['garment_type'] ?? 'order'));

        return [
            'id' => $row->getKey(),
            'orderId' => $row->getAttribute('order_id'),
            'orderReference' => $order?->displayReference(),
            'label' => $row instanceof OrderItem ? $row->name : ucfirst($garment),
            'amountPesewas' => $this->amount($list, $row),
            'feePesewas' => $row instanceof Payout ? $row->platform_fee : null,
            'status' => $list === AtelierFinanceList::PayoutsWaiting ? $row->getAttribute('status_value') : null,
            'date' => $row->getAttribute($list->dateColumn()),
        ];
    }
}
