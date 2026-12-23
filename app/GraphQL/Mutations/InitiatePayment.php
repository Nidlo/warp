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
            // The gateway's server-to-server callback is always our own
            // webhook; the client only chooses where the browser returns.
            callbackUrl: rtrim((string) config('app.url'), '/').'/api/webhooks/moolre',
            phone: $input['phone'] ?? null,
            otp: $input['otp'] ?? null,
            sessionId: $input['sessionId'] ?? null,
            idempotencyKey: $input['idempotencyKey'] ?? null,
            scheduleItemId: $input['scheduleItemId'] ?? null,
            redirectUrl: $this->safeReturnUrl((string) $input['callbackUrl'], $order->id),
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

    /**
     * The browser returns to the client-supplied URL only when it belongs to
     * one of our own frontends; anything else returns to the order's
     * payment page, so a crafted link can't send a payer to another site.
     */
    private function safeReturnUrl(string $url, string $orderId): string
    {
        $fallback = rtrim((string) config('app.frontend_url'), '/')."/orders/{$orderId}/pay/callback";

        $parts = parse_url($url);
        if (! is_array($parts) || ! isset($parts['scheme'], $parts['host'])
            || ! in_array($parts['scheme'], ['https', 'http'], true)) {
            return $fallback;
        }
        $origin = $parts['scheme'].'://'.$parts['host'].(isset($parts['port']) ? ':'.$parts['port'] : '');

        $frontend = parse_url((string) config('app.frontend_url'));
        $frontendOrigin = is_array($frontend) && isset($frontend['scheme'], $frontend['host'])
            ? $frontend['scheme'].'://'.$frontend['host'].(isset($frontend['port']) ? ':'.$frontend['port'] : '')
            : null;

        $allowed = $origin === $frontendOrigin
            || in_array($origin, (array) config('cors.allowed_origins', []), true);
        if (! $allowed) {
            foreach ((array) config('cors.allowed_origins_patterns', []) as $pattern) {
                if (is_string($pattern) && $pattern !== '' && @preg_match($pattern, $origin) === 1) {
                    $allowed = true;
                    break;
                }
            }
        }

        return $allowed ? $url : $fallback;
    }
}
