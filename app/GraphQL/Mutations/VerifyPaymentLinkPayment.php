<?php

declare(strict_types=1);

namespace App\GraphQL\Mutations;

use App\Models\Payment;
use App\Models\PaymentLink;
use App\Services\Payment\PaymentService;

/**
 * Slice 6: post-checkout verify for anonymous link payments.
 *
 * The gateway redirects the customer's browser back to
 * /pay/{token}/done?reference=NIDLO-... after the hosted checkout
 * closes. In localhost dev (and in any environment where the
 * gateway can't reach the BE webhook URL), this is the only signal
 * we get that the payment landed - so this mutation triggers a
 * server-to-server status check, which calls handlePaymentSuccess
 * on success and flips the link to `used`.
 *
 * Defense-in-depth: BOTH token and reference are required. A leaked
 * reference alone can't flip a link, and a leaked token alone can't
 * mark something paid.
 */
final readonly class VerifyPaymentLinkPayment
{
    public function __construct(
        private PaymentService $paymentService,
    ) {}

    /**
     * @param  array{token: string, reference: string}  $args
     */
    public function __invoke(mixed $root, array $args): ?PaymentLink
    {
        $link = PaymentLink::query()
            ->where('token', $args['token'])
            ->first();

        if ($link === null) {
            return null;
        }

        $payment = Payment::query()
            ->where('reference', $args['reference'])
            ->where('payment_link_id', $link->id)
            ->first();

        if ($payment === null) {
            // Reference doesn't belong to this link. Don't leak that
            // detail; return the current link unchanged.
            return $link;
        }

        $this->paymentService->checkPaymentStatus($args['reference']);

        return $link->fresh();
    }
}
