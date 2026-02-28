<?php

declare(strict_types=1);

namespace App\Services\Payment;

use App\Enums\PaymentMethod;
use App\Enums\PaymentProvider;
use App\Enums\PaymentStatus;
use App\Enums\PaymentType;
use App\Events\PaymentStatusChanged;
use App\Models\Order;
use App\Models\Payment;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

class PaymentService
{
    public function __construct(
        private readonly PaymentGatewayManager $gatewayManager,
    ) {}

    /**
     * Initiate a payment (deposit or balance) for an order.
     * Uses Moolre as primary gateway with Paystack as fallback.
     *
     * @throws ValidationException
     */
    public function initiatePayment(
        Order $order,
        User $payer,
        PaymentType $type,
        PaymentMethod $method,
        string $callbackUrl,
        ?string $phone = null,
        ?string $otp = null,
        ?string $sessionId = null,
    ): Payment {
        // If resuming OTP verification, find existing payment and verify OTP
        if ($otp !== null && $sessionId !== null) {
            return $this->resumeOtpPayment($order, $payer, $method, $callbackUrl, $phone, $otp, $sessionId);
        }

        $this->expireStalePendingPayments($order, $type);

        $this->validatePaymentInitiation($order, $payer, $type);

        $summary = $order->payment_summary;

        $amount = match ($type) {
            PaymentType::Deposit => $summary['deposit_owed'],
            PaymentType::Balance => $summary['balance_owed'],
            default => throw ValidationException::withMessages([
                'type' => ['Invalid payment type for initiation.'],
            ]),
        };

        if ($amount <= 0) {
            throw ValidationException::withMessages([
                'payment' => [ucfirst($type->value) . ' has already been fully paid.'],
            ]);
        }

        $reference = $this->generateReference($order->id);
        $phone = preg_replace('/[^0-9]/', '', $payer->phone ?? '');
        $email = $payer->email ?? "{$phone}@customers.stitchhub.com";

        $initiationData = new PaymentInitiationData(
            reference: $reference,
            amountInPesewas: $amount,
            currency: 'GHS',
            method: $method,
            callbackUrl: $callbackUrl,
            email: $email,
            phone: $phone,
            description: "StitchHub {$type->value} for order",
            metadata: [
                'order_id' => $order->id,
                'payment_type' => $type->value,
                'payer_id' => $payer->id,
            ],
        );

        // Use gateway manager (Moolre primary, Paystack fallback)
        $response = $this->gatewayManager->initializePayment($initiationData);

        // Create payment record
        $payment = Payment::create([
            'order_id' => $order->id,
            'payer_id' => $payer->id,
            'amount' => $amount,
            'currency' => 'GHS',
            'type' => $type,
            'method' => $method,
            'status' => PaymentStatus::Pending,
            'reference' => $reference,
            'provider' => $response->provider,
        ]);

        if (! $response->success) {
            $payment->update([
                'status' => PaymentStatus::Failed,
                'metadata' => ['error' => $response->message],
            ]);

            throw ValidationException::withMessages([
                'payment' => [$response->message],
            ]);
        }

        // Handle Moolre OTP requirement (first-time payer)
        if ($response->requiresOtp) {
            $payment->update([
                'session_id' => $response->sessionId,
                'metadata' => [
                    'requires_otp' => true,
                    'gateway_code' => $response->data['code'] ?? null,
                ],
            ]);

            return $payment->refresh();
        }

        // Store provider response data
        $payment->update([
            'provider_reference' => $response->providerReference,
            'provider_status' => $response->providerStatus,
            'metadata' => [
                'authorization_url' => $response->authorizationUrl,
            ],
        ]);

        return $payment->refresh();
    }

    /**
     * Resume a payment that required OTP verification (Moolre-specific).
     *
     * @throws ValidationException
     */
    private function resumeOtpPayment(
        Order $order,
        User $payer,
        PaymentMethod $method,
        string $callbackUrl,
        ?string $phone,
        string $otp,
        string $sessionId,
    ): Payment {
        $payment = Payment::where('order_id', $order->id)
            ->where('payer_id', $payer->id)
            ->where('session_id', $sessionId)
            ->where('status', PaymentStatus::Pending)
            ->first();

        if ($payment === null) {
            throw ValidationException::withMessages([
                'payment' => ['Payment session not found. Please start a new payment.'],
            ]);
        }

        $phone = preg_replace('/[^0-9]/', '', $payer->phone ?? '');
        $email = $payer->email ?? "{$phone}@customers.stitchhub.com";

        $initiationData = new PaymentInitiationData(
            reference: $payment->reference,
            amountInPesewas: $payment->amount,
            currency: 'GHS',
            method: $method,
            callbackUrl: $callbackUrl,
            email: $email,
            phone: $phone,
            otp: $otp,
            sessionId: $sessionId,
            description: 'StitchHub payment OTP verification',
            metadata: [
                'order_id' => $order->id,
                'payment_type' => $payment->type->value,
                'payer_id' => $payer->id,
            ],
        );

        // OTP is Moolre-only — call Moolre directly
        $gateway = $this->gatewayManager->gateway(PaymentProvider::Moolre);
        $response = $gateway->initializePayment($initiationData);

        if (! $response->success) {
            $payment->update([
                'metadata' => array_merge($payment->metadata ?? [], [
                    'otp_error' => $response->message,
                ]),
            ]);

            throw ValidationException::withMessages([
                'payment' => [$response->message],
            ]);
        }

        $payment->update([
            'provider_reference' => $response->providerReference,
            'provider_status' => $response->providerStatus,
            'session_id' => null, // Clear session after successful OTP
            'metadata' => array_merge($payment->metadata ?? [], [
                'otp_verified' => true,
                'authorization_url' => $response->authorizationUrl,
            ]),
        ]);

        return $payment->refresh();
    }

    /**
     * Check payment status by verifying with the appropriate gateway.
     */
    public function checkPaymentStatus(string $reference): ?Payment
    {
        $payment = Payment::where('reference', $reference)->first();

        if ($payment === null) {
            return null;
        }

        if (! $payment->isPending()) {
            return $payment;
        }

        $response = $this->gatewayManager->checkStatus($payment->provider, $reference);

        if ($response->success && $response->providerStatus !== null) {
            $payment->update(['provider_status' => $response->providerStatus]);

            if ($response->providerStatus === 'success') {
                return $this->markPaymentSuccess($payment, $response->data);
            }

            if ($response->providerStatus === 'failed') {
                return $this->markPaymentFailed($payment, $response->data);
            }
        }

        return $payment;
    }

    /**
     * Process a successful payment (from webhook or poll).
     * Idempotent: if already success, returns early.
     */
    public function handlePaymentSuccess(string $reference, array $data): ?Payment
    {
        $payment = Payment::where('reference', $reference)->first();

        if ($payment === null) {
            Log::warning('Webhook: payment not found', ['reference' => $reference]);

            return null;
        }

        if ($payment->isSuccess()) {
            return $payment;
        }

        return $this->markPaymentSuccess($payment, $data);
    }

    /**
     * Process a failed payment (from webhook).
     */
    public function handlePaymentFailed(string $reference, array $data): ?Payment
    {
        $payment = Payment::where('reference', $reference)->first();

        if ($payment === null) {
            Log::warning('Webhook: payment not found', ['reference' => $reference]);

            return null;
        }

        if ($payment->isFailed()) {
            return $payment;
        }

        return $this->markPaymentFailed($payment, $data);
    }

    /**
     * Initiate a refund for a successful payment.
     * Uses the gateway that processed the original payment.
     */
    public function initiateRefund(Payment $payment): Payment
    {
        if (! $payment->isSuccess()) {
            Log::warning('Attempted refund on non-successful payment', [
                'payment_id' => $payment->id,
                'status' => $payment->status->value,
            ]);

            return $payment;
        }

        $response = $this->gatewayManager->initiateRefund(
            $payment->provider,
            $payment->reference,
        );

        if ($response->success) {
            $payment->update([
                'status' => PaymentStatus::Refunded,
                'metadata' => array_merge($payment->metadata ?? [], [
                    'refund' => $response->data,
                ]),
            ]);

            $this->dispatchPaymentStatusChanged($payment->refresh());
        } else {
            Log::error('Refund failed', [
                'payment_id' => $payment->id,
                'provider' => $payment->provider->value,
                'message' => $response->message,
            ]);
        }

        return $payment->refresh();
    }

    /**
     * Process a refund confirmation from webhook.
     */
    public function handleRefundProcessed(string $reference, array $data): ?Payment
    {
        $payment = Payment::where('reference', $reference)->first();

        if ($payment === null) {
            Log::warning('Webhook: refund payment not found', ['reference' => $reference]);

            return null;
        }

        $payment->update([
            'status' => PaymentStatus::Refunded,
            'metadata' => array_merge($payment->metadata ?? [], ['refund_data' => $data]),
        ]);

        $this->dispatchPaymentStatusChanged($payment->refresh());

        return $payment->refresh();
    }

    public function calculateDeposit(int $confirmedPrice): int
    {
        return (int) ceil($confirmedPrice / 2);
    }

    public function calculateBalance(int $confirmedPrice): int
    {
        return $confirmedPrice - $this->calculateDeposit($confirmedPrice);
    }

    // ── Private Helpers ─────────────────────────────────────────

    /**
     * @throws ValidationException
     */
    private function validatePaymentInitiation(Order $order, User $payer, PaymentType $type): void
    {
        if ($order->confirmed_price === null) {
            throw ValidationException::withMessages([
                'order' => ['Order must have a confirmed price before payment.'],
            ]);
        }

        $isClient = $order->client_id === $payer->id;
        $isDesignerOnInternal = $order->is_internal && $order->client_id === null && $order->designer_id === $payer->id;

        if (! $isClient && ! $isDesignerOnInternal) {
            throw ValidationException::withMessages([
                'authorization' => ['Only the client can make payments for this order.'],
            ]);
        }

        $summary = $order->payment_summary;

        if ($type === PaymentType::Deposit) {
            if ($summary && $summary['deposit_owed'] <= 0) {
                throw ValidationException::withMessages([
                    'payment' => ['Deposit has already been paid for this order.'],
                ]);
            }
        }

        if ($type === PaymentType::Balance) {
            if ($summary && $summary['deposit_owed'] > 0) {
                throw ValidationException::withMessages([
                    'payment' => ['Deposit must be paid before balance payment.'],
                ]);
            }

            if ($summary && $summary['balance_owed'] <= 0) {
                throw ValidationException::withMessages([
                    'payment' => ['Balance has already been paid for this order.'],
                ]);
            }
        }
    }

    private function markPaymentSuccess(Payment $payment, array $data): Payment
    {
        DB::transaction(function () use ($payment, $data) {
            $payment->update([
                'status' => PaymentStatus::Success,
                'provider_status' => $data['status'] ?? ($data['txstatus'] ?? 'success'),
                'paid_at' => now(),
                'metadata' => array_merge($payment->metadata ?? [], [
                    'gateway_response' => $data['gateway_response'] ?? null,
                    'channel' => $data['channel'] ?? null,
                    'ip_address' => $data['ip_address'] ?? null,
                    'transaction_id' => $data['transactionid'] ?? null,
                    'third_party_ref' => $data['thirdpartyref'] ?? null,
                ]),
            ]);
        });

        $this->dispatchPaymentStatusChanged($payment->refresh());

        return $payment->refresh();
    }

    private function markPaymentFailed(Payment $payment, array $data): Payment
    {
        $payment->update([
            'status' => PaymentStatus::Failed,
            'provider_status' => $data['status'] ?? ($data['txstatus'] ?? 'failed'),
            'metadata' => array_merge($payment->metadata ?? [], [
                'gateway_response' => $data['gateway_response'] ?? null,
            ]),
        ]);

        $this->dispatchPaymentStatusChanged($payment->refresh());

        return $payment->refresh();
    }

    /**
     * Mark stale pending payments as expired/failed so they don't block new attempts.
     * Payments older than 10 minutes are considered stale.
     */
    private function expireStalePendingPayments(Order $order, PaymentType $type): void
    {
        $order->payments()
            ->where('type', $type)
            ->where('status', PaymentStatus::Pending)
            ->where('created_at', '<', now()->subMinutes(10))
            ->update([
                'status' => PaymentStatus::Failed,
                'provider_status' => 'expired',
            ]);
    }

    private function dispatchPaymentStatusChanged(Payment $payment): void
    {
        try {
            PaymentStatusChanged::dispatch($payment);
        } catch (\Throwable $e) {
            Log::warning('Failed to broadcast PaymentStatusChanged event', [
                'payment_id' => $payment->id,
                'status' => $payment->status->value,
                'error' => $e->getMessage(),
            ]);
        }
    }

    private function generateReference(string $orderId): string
    {
        $shortId = substr($orderId, 0, 8);

        return 'STITCH-' . $shortId . '-' . time();
    }
}
