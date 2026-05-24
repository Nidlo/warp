<?php

declare(strict_types=1);

namespace App\GraphQL\Mutations;

use App\Enums\PaymentLinkStatus;
use App\Enums\PaymentMethod;
use App\Models\PaymentLink;
use App\Services\Payment\PaymentService;
use Illuminate\Validation\ValidationException;

/**
 * Slice 3b: anonymous payment-by-link initiation.
 *
 * PUBLIC mutation - no @guard. Throttled via the
 * `payment-link-initiate` named limiter so a stolen token can't be
 * burned through. Wraps PaymentService::initiateByLink, which handles
 * the gateway call + payment row creation. The link's status flip
 * happens later in markPaymentSuccess via the webhook.
 *
 * The gateway webhook URL is derived server-side from config('app.url')
 * so the FE never dictates where the BE receives the settlement
 * callback. The FE only provides redirectUrl - where the customer's
 * browser lands after the hosted checkout closes.
 */
final readonly class InitiatePaymentByLink
{
    public function __construct(
        private PaymentService $paymentService,
    ) {}

    /**
     * @param  array{input: array{token: string, method: string, redirectUrl?: ?string, phone?: ?string, idempotencyKey?: ?string}}  $args
     * @return array{payment: \App\Models\Payment, authorizationUrl: string|null, isMomo: bool, requiresOtp: bool, sessionId: string|null}
     */
    public function __invoke(mixed $root, array $args): array
    {
        $input = $args['input'];

        $link = PaymentLink::query()
            ->where('token', $input['token'])
            ->first();

        if ($link === null) {
            throw ValidationException::withMessages([
                'token' => ['This payment link is no longer valid.'],
            ]);
        }

        if ($link->status === PaymentLinkStatus::Revoked) {
            throw ValidationException::withMessages([
                'token' => ['The designer revoked this link.'],
            ]);
        }

        if ($link->status === PaymentLinkStatus::Used) {
            throw ValidationException::withMessages([
                'token' => ['This link has already been paid.'],
            ]);
        }

        $payment = $this->paymentService->initiateByLink(
            link: $link,
            method: PaymentMethod::from($input['method']),
            callbackUrl: rtrim((string) config('app.url'), '/').'/api/webhooks/moolre',
            phone: $input['phone'] ?? null,
            idempotencyKey: $input['idempotencyKey'] ?? null,
            redirectUrl: $input['redirectUrl'] ?? null,
        );

        return [
            'payment' => $payment,
            'authorizationUrl' => $payment->metadata['authorization_url'] ?? null,
            'isMomo' => $payment->isMomo(),
            'requiresOtp' => false,
            'sessionId' => null,
        ];
    }
}
