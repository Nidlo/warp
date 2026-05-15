<?php

declare(strict_types=1);

namespace App\GraphQL\Queries;

use App\Enums\PayoutStatus;
use App\Models\Payout;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;

/**
 * Designer-only earnings summary derived from the `payouts` table.
 *
 * Replaces `myWalletBalance`, which framed payouts as a withdrawable
 * platform-held balance. Nidlo never holds funds - every line item
 * here is a transfer that either reached the designer's MoMo (success)
 * or is waiting on their payout-account setup (wallet_pending) /
 * retry (failed).
 *
 * Window semantics: `from` and `to` are inclusive and gate on
 * `payouts.created_at`. We use created_at rather than transferred_at
 * so wallet_pending rows (no transferred_at yet) still appear in their
 * earning window - the FE's "you earned X this month" shouldn't drop
 * the un-disbursed ones.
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

        $payouts = Payout::query()
            ->where('designer_id', Auth::id())
            ->whereBetween('created_at', [$from, $to])
            ->orderByDesc('created_at')
            ->get();

        $grossPesewas = (int) $payouts->sum('gross_amount');
        $feePesewas = (int) $payouts->sum('platform_fee');
        $netPesewas = (int) $payouts->sum('net_amount');

        $paidOutPesewas = (int) $payouts
            ->where('status', PayoutStatus::Success)
            ->sum('net_amount');

        $awaitingPayoutSetupPesewas = (int) $payouts
            ->where('status', PayoutStatus::WalletPending)
            ->sum('net_amount');

        return [
            'ordersCount' => $payouts->pluck('order_id')->unique()->count(),
            'grossPesewas' => $grossPesewas,
            'feePesewas' => $feePesewas,
            'netPesewas' => $netPesewas,
            'paidOutPesewas' => $paidOutPesewas,
            'awaitingPayoutSetupPesewas' => $awaitingPayoutSetupPesewas,
            'breakdown' => $payouts->map(function (Payout $p): array {
                /** @var PayoutStatus $status */
                $status = $p->status;

                return [
                    'payoutId' => $p->id,
                    'orderId' => $p->order_id,
                    'grossPesewas' => (int) $p->gross_amount,
                    'feePesewas' => (int) $p->platform_fee,
                    'netPesewas' => (int) $p->net_amount,
                    'status' => $status->value,
                    'transferredAt' => $p->transferred_at,
                    'createdAt' => $p->created_at,
                ];
            })->values()->all(),
        ];
    }
}
