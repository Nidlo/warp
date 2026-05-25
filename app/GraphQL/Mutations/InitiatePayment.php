<?php

declare(strict_types=1);

namespace App\GraphQL\Mutations;

use App\Enums\PaymentMethod;
use App\Enums\PaymentType;
use App\Models\Order;
use App\Models\User;
use App\Services\Payment\PaymentService;
use Illuminate\Support\Facades\Auth;

final readonly class InitiatePayment
{
    public function __construct(
        private PaymentService $paymentService,
    ) {}

    /**
     * @param  array{input: array{orderId: string, type: string, method: string, callbackUrl: string, phone?: string, otp?: string, sessionId?: string, idempotencyKey?: string, scheduleItemId?: ?string}}  $args
     * @return array{payment: \App\Models\Payment, authorizationUrl: string|null, isMomo: bool, requiresOtp: bool, sessionId: string|null}
     */
    public function __invoke(mixed $_, array $args): array
    {
        $input = $args['input'];
        /** @var User $payer */
        $payer = Auth::user();
        $order = Order::findOrFail($input['orderId']);

        $payment = $this->paymentService->initiatePayment(
            order: $order,
            payer: $payer,
            type: PaymentType::from($input['type']),
            method: PaymentMethod::from($input['method']),
            callbackUrl: $input['callbackUrl'],
            phone: $input['phone'] ?? null,
            otp: $input['otp'] ?? null,
            sessionId: $input['sessionId'] ?? null,
            idempotencyKey: $input['idempotencyKey'] ?? null,
            scheduleItemId: $input['scheduleItemId'] ?? null,
        );

        $requiresOtp = ($payment->metadata['requires_otp'] ?? false) === true;

        return [
            'payment' => $payment,
            'authorizationUrl' => $payment->metadata['authorization_url'] ?? null,
            'isMomo' => $payment->isMomo(),
            'requiresOtp' => $requiresOtp,
            'sessionId' => $requiresOtp ? $payment->session_id : null,
        ];
    }
}
