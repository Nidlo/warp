<?php

declare(strict_types=1);

namespace App\Services\Payment;

use App\Enums\ExternalPaymentMethod;
use App\Enums\ExternalPaymentStatus;
use App\Models\ExternalPayment;
use App\Models\Order;
use App\Models\User;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

class ExternalPaymentService
{
    /**
     * Record an external/offline payment on an order. Purely
     * record-keeping - no fee deduction or payout processing.
     *
     * Either party can record:
     *   - Designer records      -> auto-confirmed (the designer
     *                              knows the money landed in their
     *                              wallet; no second-step needed).
     *   - Client records        -> pending until designer confirms
     *                              (preserves the trust handshake).
     *
     * Anyone else is rejected. The role check moved here from the
     * resolver so the auto-confirm logic lives next to the status
     * decision instead of getting split across files.
     */
    public function recordPayment(
        Order $order,
        User $recorder,
        int $amountInPesewas,
        ExternalPaymentMethod $method,
        string $paidAt,
        ?string $notes = null,
        ?array $proofImages = null,
    ): ExternalPayment {
        $recorderIsDesigner = $order->designer_id === $recorder->id;
        $recorderIsClient = $order->client_id === $recorder->id;

        if (! $recorderIsDesigner && ! $recorderIsClient) {
            throw ValidationException::withMessages([
                'order' => 'You can only record payments for your own orders.',
            ]);
        }

        if ($amountInPesewas <= 0) {
            throw ValidationException::withMessages([
                'amount' => 'Amount must be greater than zero.',
            ]);
        }

        // M-8 - guard against accidental double-entry. If the same actor
        // logged the same amount on the same order in the last hour, treat
        // the second submission as a duplicate. Rejected/cancelled records
        // don't count, so a user who legitimately re-tries after rejection
        // can still log the new attempt.
        $duplicate = ExternalPayment::where('order_id', $order->id)
            ->where('recorded_by', $recorder->id)
            ->where('amount', $amountInPesewas)
            ->whereIn('status', [
                ExternalPaymentStatus::Pending,
                ExternalPaymentStatus::Confirmed,
            ])
            ->where('created_at', '>=', now()->subHour())
            ->first();
        if ($duplicate !== null) {
            throw ValidationException::withMessages([
                'amount' => 'A matching payment was already recorded in the last hour. '
                    .'Edit the existing record if details changed.',
            ]);
        }

        $status = $recorderIsDesigner
            ? ExternalPaymentStatus::Confirmed
            : ExternalPaymentStatus::Pending;

        return ExternalPayment::create([
            'order_id' => $order->id,
            'recorded_by' => $recorder->id,
            'amount' => $amountInPesewas,
            'method' => $method,
            'status' => $status,
            // Designer-recorded rows close the trust handshake on the
            // same write - we attribute the confirmation to the
            // recorder so audit shows who marked it confirmed.
            'confirmed_by' => $recorderIsDesigner ? $recorder->id : null,
            'paid_at' => $paidAt,
            'notes' => $notes,
            'proof_images' => $proofImages,
        ]);
    }

    /**
     * Designer confirms an external payment record.
     */
    public function confirmPayment(ExternalPayment $payment, User $designer): ExternalPayment
    {
        $this->validateDesignerAction($payment, $designer);

        $payment->update([
            'status' => ExternalPaymentStatus::Confirmed,
            'confirmed_by' => $designer->id,
        ]);

        Log::info('External payment confirmed', [
            'external_payment_id' => $payment->id,
            'confirmed_by' => $designer->id,
        ]);

        return $payment->refresh();
    }

    /**
     * Designer rejects an external payment record.
     */
    public function rejectPayment(ExternalPayment $payment, User $designer, ?string $reason = null): ExternalPayment
    {
        $this->validateDesignerAction($payment, $designer);

        $payment->update([
            'status' => ExternalPaymentStatus::Rejected,
            'confirmed_by' => $designer->id,
            'rejection_reason' => $reason,
        ]);

        Log::info('External payment rejected', [
            'external_payment_id' => $payment->id,
            'rejected_by' => $designer->id,
            'reason' => $reason,
        ]);

        return $payment->refresh();
    }

    /**
     * Validate that the designer is authorized to confirm/reject this payment.
     */
    private function validateDesignerAction(ExternalPayment $payment, User $designer): void
    {
        if (! $payment->isPending()) {
            throw ValidationException::withMessages([
                'status' => 'This payment has already been '.$payment->status->value.'.',
            ]);
        }

        $order = $payment->order;
        if ($order === null || $order->designer_id !== $designer->id) {
            throw ValidationException::withMessages([
                'order' => 'You are not the designer for this order.',
            ]);
        }
    }
}
