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
 * the gateway call + OTP flow + payment row creation. The link's
 * status flip happens later in markPaymentSuccess via the webhook.
 */
final readonly class InitiatePaymentByLink
{
    public function __construct(
        private PaymentService $paymentService,
    ) {}

    /**
     * @param  array{input: array{token: string, method: string, callbackUrl: string, redirectUrl?: ?string, phone?: ?string, idempotencyKey?: ?string}}  $args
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
            callbackUrl: $input['callbackUrl'],
            phone: $input['phone'] ?? null,
            idempotencyKey: $input['idempotencyKey'] ?? null,
            redirectUrl: $input['redirectUrl'] ?? null,
        );

        // Slice 6: hosted-link flow - no OTP step on our side, Moolre's
        // POS page handles MoMo + Card + OTP + PIN. The FE follows the
        // authorizationUrl and the webhook closes things out.
        return [
            'payment' => $payment,
            'authorizationUrl' => $payment->metadata['authorization_url'] ?? null,
            'isMomo' => $payment->isMomo(),
            'requiresOtp' => false,
            'sessionId' => null,
        ];
    }
}
