<?php

declare(strict_types=1);

namespace App\GraphQL\Queries;

use App\Models\Payment;

/**
 * Pure DB-only lookup by payment reference. Closes the audit gap A3
 * (FE-PAY-REF) — the FE callback page needs to cross-check the URL's
 * `orderId` against the payment's actual `order_id` to spot a tampered
 * callback. `paymentStatus` does the same lookup but ALSO triggers a
 * gateway poll for pending payments — too heavy to call on every
 * callback render. This query is the side-effect-free read.
 *
 * Authorization: only the payer or the order's client / designer can
 * see the row; everyone else gets null (not 403, to avoid leaking
 * existence).
 */
final readonly class PaymentByReference
{
    /**
     * @param  array{reference: string}  $args
     */
    public function __invoke(mixed $root, array $args): ?Payment
    {
        /** @var \App\Models\User $user */
        $user = auth()->user();

        $payment = Payment::query()->where('reference', $args['reference'])->first();
        if ($payment === null) {
            return null;
        }

        if ($payment->payer_id !== $user->id) {
            $order = $payment->order;
            if ($order === null
                || ($order->client_id !== $user->id && $order->designer_id !== $user->id)) {
                return null;
            }
        }

        return $payment;
    }
}
