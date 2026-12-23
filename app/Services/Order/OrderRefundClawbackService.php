<?php

declare(strict_types=1);

namespace App\Services\Order;

use App\Enums\PaymentStatus;
use App\Enums\PayoutStatus;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Payout;
use App\Models\User;
use App\Services\Payment\PaymentService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Refunds an order's payments and takes the matching payout back from the
 * designer. Used by order cancellation, the admin "Refund + clawback"
 * action and dispute resolution.
 *
 * Refunds run outside any transaction (they call the gateway). The
 * designer is debited only for a payment whose refund is confirmed, so a
 * failed or unconfirmed refund never claws money back from the designer
 * while the client is still unpaid. Running it again after finance
 * confirms a pending refund completes the clawback; each payout records
 * what was taken so nothing is debited twice.
 */
class OrderRefundClawbackService
{
    public function __construct(
        private readonly PaymentService $paymentService,
    ) {}

    /**
     * @param  int|null  $amountPesewas  Total to refund across the order; null refunds everything paid.
     * @return array{refunded_payments: int, refunds_pending: int, refund_failures: int, clawback_payouts: int, clawback_total_pesewas: int}
     */
    public function execute(Order $order, string $reason, ?int $amountPesewas = null): array
    {
        $result = [
            'refunded_payments' => 0,
            'refunds_pending' => 0,
            'refund_failures' => 0,
            'clawback_payouts' => 0,
            'clawback_total_pesewas' => 0,
        ];

        $remaining = $amountPesewas;

        $payments = $order->payments()
            ->where('status', PaymentStatus::Success)
            ->oldest('paid_at')
            ->get();

        foreach ($payments as $payment) {
            /** @var Payment $payment */
            if ($remaining !== null && $remaining <= 0) {
                break;
            }

            $amount = $remaining === null ? null : min($remaining, $payment->refundableAmount());

            try {
                $payment->forceFill(['refund_reason' => $reason])->save();
                $refunded = $this->paymentService->initiateRefund($payment, $amount);
            } catch (Throwable $e) {
                Log::warning('Refund failed during refund-with-clawback', [
                    'order_id' => $order->id,
                    'payment_id' => $payment->id,
                    'exception' => $e->getMessage(),
                ]);
                $result['refund_failures']++;

                continue;
            }

            if ($refunded->status === PaymentStatus::Refunded) {
                $result['refunded_payments']++;
                if ($remaining !== null) {
                    $remaining -= (int) ($refunded->metadata['refunded_amount_pesewas'] ?? $amount);
                }
            } elseif ($refunded->refundIsProcessing()) {
                $result['refunds_pending']++;
            } else {
                $result['refund_failures']++;
            }
        }

        $refundedPayments = $order->payments()
            ->where('status', PaymentStatus::Refunded)
            ->with('payout')
            ->get();

        foreach ($refundedPayments as $payment) {
            /** @var Payment $payment */
            $clawed = $this->clawBack($payment, $reason);
            if ($clawed > 0) {
                $result['clawback_payouts']++;
                $result['clawback_total_pesewas'] += $clawed;
            }
        }

        return $result;
    }

    /**
     * Take back the designer's share of a refunded payment, in proportion
     * to how much of it was refunded. Returns the pesewas debited.
     */
    private function clawBack(Payment $payment, string $reason): int
    {
        // Refunds recorded before amounts were tracked were clawed back by
        // the old flow at the time; they carry no amount and are skipped.
        if ($payment->payout === null || ! isset($payment->metadata['refunded_amount_pesewas'])) {
            return 0;
        }

        return DB::transaction(function () use ($payment, $reason): int {
            /** @var Payout $payout */
            $payout = Payout::query()->lockForUpdate()->findOrFail($payment->payout->id);

            if (isset($payout->metadata['clawback_pesewas'])) {
                return 0;
            }

            $refunded = (int) $payment->metadata['refunded_amount_pesewas'];
            $fullRefund = $refunded >= $payment->refundableAmount();
            $share = $fullRefund
                ? $payout->net_amount
                : intdiv($payout->net_amount * $refunded, max(1, $payment->refundableAmount()));

            // Money still in the designer's wallet (never sent, or sent and
            // reversed) is taken back and the payout closed so it is not paid
            // later. A partial refund on such a payout needs a person to
            // split it, so it is left for finance.
            $inWallet = in_array($payout->status, [PayoutStatus::WalletPending, PayoutStatus::Failed], true);
            if (! in_array($payout->status, [PayoutStatus::Success, PayoutStatus::WalletPending, PayoutStatus::Failed], true)
                || ($inWallet && ! $fullRefund)) {
                Log::warning('Refund clawback needs finance review', [
                    'payout_id' => $payout->id,
                    'payout_status' => $payout->status->value,
                    'refunded_pesewas' => $refunded,
                ]);

                return 0;
            }

            /** @var User|null $designer */
            $designer = $payout->designer;
            if ($designer === null || $share <= 0) {
                return 0;
            }

            $designer->forceWithdraw($share, [
                'type' => 'payout_clawback',
                'payout_id' => $payout->id,
                'order_id' => $payout->order_id,
                'reason' => $reason,
            ]);

            $payout->update([
                'status' => $inWallet ? PayoutStatus::Refunded : $payout->status,
                'metadata' => array_merge($payout->metadata ?? [], [
                    'clawback_pesewas' => $share,
                    'clawback_at' => now()->toIso8601String(),
                ]),
            ]);

            return $share;
        });
    }
}
