<?php

declare(strict_types=1);

namespace App\GraphQL\Queries;

use App\Enums\ExternalPaymentStatus;
use App\Enums\PayoutStatus;
use App\Models\ExternalPayment;
use App\Models\Payout;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;

/**
 * Designer-only earnings summary across both income paths.
 *
 * Two sources feed the report:
 *   - `payouts`           : money that flowed through Moolre/Paystack
 *                           with the platform fee already deducted.
 *   - `external_payments` : offline payments (cash, direct MoMo, bank)
 *                           that the designer or client recorded and
 *                           that have been confirmed. No platform fee
 *                           is charged on offline, so gross == net for
 *                           that slice.
 *
 * Total `grossPesewas` / `netPesewas` are the combined sum of both
 * sources so the headline matches the dashboard panel's "all-time"
 * net (Slice 1). The offline-only subtotals are exposed separately
 * (`offlineGrossPesewas`, `offlineCount`) so the FE can break the
 * total down without re-doing the addition.
 *
 * Window semantics: `from` and `to` are inclusive and gate on
 * `created_at` of each row (payouts.created_at and
 * external_payments.created_at respectively).
 */
class MyEarningsSummary
{
    /**
     * @param  array{from?: ?CarbonInterface, to?: ?CarbonInterface}  $args
     * @return array<string, mixed>
     */
    public function __invoke(mixed $root, array $args): array
    {
        $from = $args['from'] ?? Carbon::now()->startOfMonth();
        $to = $args['to'] ?? Carbon::now();
        $designerId = Auth::id();

        $payouts = Payout::query()
            ->where('designer_id', $designerId)
            ->personal()
            ->whereBetween('created_at', [$from, $to])
            ->orderByDesc('created_at')
            ->get();

        // Confirmed externals only - pending offlines aren't money the
        // designer has agreed they received yet, so they shouldn't move
        // gross/net. The dashboard panel surfaces pendings in its own
        // bucket (Slice 1).
        $externals = ExternalPayment::query()
            ->whereHas('order', fn ($q) => $q->where('designer_id', $designerId)->whereNull('organization_id'))
            ->where('status', ExternalPaymentStatus::Confirmed)
            ->whereBetween('created_at', [$from, $to])
            ->with('order:id,designer_id')
            ->orderByDesc('created_at')
            ->get();

        $payoutGross = (int) $payouts->sum('gross_amount');
        $payoutFee = (int) $payouts->sum('platform_fee');
        $payoutNet = (int) $payouts->sum('net_amount');

        // No fee on offline - the money never flowed through Nidlo,
        // so net == gross for the offline slice.
        $offlineGross = (int) $externals->sum('amount');
        $offlineCount = $externals->count();

        $paidOutPesewas = (int) $payouts
            ->where('status', PayoutStatus::Success)
            ->sum('net_amount');

        $awaitingPayoutSetupPesewas = (int) $payouts
            ->where('status', PayoutStatus::WalletPending)
            ->sum('net_amount');

        // ordersCount dedupes across both sources - one order with both
        // a payout AND a confirmed offline payment still counts once.
        $orderIds = $payouts->pluck('order_id')
            ->concat($externals->pluck('order_id'))
            ->unique();

        $breakdown = $payouts->map(function (Payout $p): array {
            /** @var PayoutStatus $status */
            $status = $p->status;

            return [
                'source' => 'app',
                'payoutId' => $p->id,
                'orderId' => $p->order_id,
                'grossPesewas' => (int) $p->gross_amount,
                'feePesewas' => (int) $p->platform_fee,
                'netPesewas' => (int) $p->net_amount,
                'status' => $status->value,
                'transferredAt' => $p->transferred_at,
                'createdAt' => $p->created_at,
            ];
        })->concat($externals->map(function (ExternalPayment $ep): array {
            return [
                'source' => 'offline',
                'payoutId' => $ep->id, // FE keys off this; reuse the field.
                'orderId' => $ep->order_id,
                'grossPesewas' => (int) $ep->amount,
                'feePesewas' => 0,
                'netPesewas' => (int) $ep->amount,
                'status' => 'success', // confirmed offline = settled
                'transferredAt' => $ep->paid_at,
                'createdAt' => $ep->created_at,
            ];
        }))
            ->sortByDesc('createdAt')
            ->values()
            ->all();

        return [
            'ordersCount' => $orderIds->count(),
            'grossPesewas' => $payoutGross + $offlineGross,
            'feePesewas' => $payoutFee,
            'netPesewas' => $payoutNet + $offlineGross,
            'paidOutPesewas' => $paidOutPesewas,
            'awaitingPayoutSetupPesewas' => $awaitingPayoutSetupPesewas,
            'offlineGrossPesewas' => $offlineGross,
            'offlineCount' => $offlineCount,
            'breakdown' => $breakdown,
        ];
    }
}
