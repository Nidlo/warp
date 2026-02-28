<?php

declare(strict_types=1);

namespace App\GraphQL\Queries;

use App\Models\Payment;
use App\Services\Payment\PaymentService;

final readonly class PaymentStatus
{
    public function __construct(
        private PaymentService $paymentService,
    ) {}

    /**
     * @param  array{reference: string}  $args
     */
    public function __invoke(mixed $root, array $args): ?Payment
    {
        /** @var \App\Models\User $user */
        $user = auth()->user();
        $payment = $this->paymentService->checkPaymentStatus($args['reference']);

        // Ensure the requesting user is the payer or a participant of the order
        if ($payment !== null && $payment->payer_id !== $user->id) {
            $order = $payment->order;
            if ($order->client_id !== $user->id && $order->designer_id !== $user->id) {
                return null; // Don't expose payment to non-participants
            }
        }

        return $payment;
    }
}
