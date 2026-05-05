<?php

declare(strict_types=1);

namespace App\Services\Order;

use App\Enums\PaymentStatus;
use App\Enums\PayoutStatus;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Payout;
use App\Services\Payment\PaymentService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Shared refund + designer-wallet clawback path used by both:
 *  - ViewOrder admin refund_with_clawback action (QA-AD-ORDER-004)
 *  - DisputeService::resolve when resolution=Refund/PartialRefund (QA-AD-DISPUTE-004)
 *
 * Refunds every successful payment for the order (calling PaymentService::initiateRefund)
 * AND force-debits the designer's virtual wallet for every successful payout. forceWithdraw
 * is intentional: the clawback must succeed even after the designer has already withdrawn
 * to their MoMo wallet — the ledger goes negative until reconciled.
 */
class OrderRefundClawbackService
{
    public function __construct(
        private readonly PaymentService $paymentService,
    ) {}

    /**
     * @return array{refunded_payments: int, refund_failures: int, clawback_payouts: int, clawback_total_pesewas: int}
     */
    public function execute(Order $order, string $reason): array
    {
        $refundedPayments = 0;
        $refundFailures = 0;
        $clawbackTotalPesewas = 0;
        $clawbackPayouts = 0;

        DB::transaction(function () use ($order, $reason, &$refundedPayments, &$refundFailures, &$clawbackTotalPesewas, &$clawbackPayouts): void {
            // 1) Refund every successful payment.
            $successPayments = $order->payments()
                ->where('status', PaymentStatus::Success->value)
                ->get();

            foreach ($successPayments as $payment) {
                /** @var Payment $payment */
                try {
                    $payment->forceFill(['refund_reason' => $reason])->save();
                    $this->paymentService->initiateRefund($payment);
                    $refundedPayments++;
                } catch (Throwable $e) {
                    $refundFailures++;
                    Log::warning('Refund failed during refund-with-clawback', [
                        'order_id' => $order->id,
                        'payment_id' => $payment->id,
                        'exception' => $e->getMessage(),
                    ]);
                }
            }

            // 2) Claw back from designer wallet for every successful payout.
            $successPayouts = $order->payouts()
                ->where('status', PayoutStatus::Success->value)
                ->get();

            foreach ($successPayouts as $payout) {
                /** @var Payout $payout */
                $designer = $payout->designer;
                if ($designer === null) {
                    continue;
                }

                $designer->forceWithdraw($payout->net_amount, [
                    'type' => 'payout_clawback',
                    'payout_id' => $payout->id,
                    'order_id' => $order->id,
                    'reason' => $reason,
                ]);

                $clawbackTotalPesewas += $payout->net_amount;
                $clawbackPayouts++;
            }
        });

        return [
            'refunded_payments' => $refundedPayments,
            'refund_failures' => $refundFailures,
            'clawback_payouts' => $clawbackPayouts,
            'clawback_total_pesewas' => $clawbackTotalPesewas,
        ];
    }
}
