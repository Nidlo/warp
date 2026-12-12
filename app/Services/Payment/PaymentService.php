<?php

declare(strict_types=1);

namespace App\Services\Payment;

use App\Enums\MomoNetwork;
use App\Enums\OrderStatus;
use App\Enums\PaymentLinkStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentProvider;
use App\Enums\PaymentStatus;
use App\Enums\PaymentType;
use App\Events\PaymentStatusChanged;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PaymentLink;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class PaymentService
{
    public function __construct(
        private readonly PaymentGatewayManager $gatewayManager,
        private readonly SurchargeService $surchargeService,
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
        ?string $idempotencyKey = null,
        ?string $scheduleItemId = null,
        ?string $redirectUrl = null,
    ): Payment {
        // If resuming OTP verification, find existing payment and verify OTP
        if ($otp !== null && $sessionId !== null) {
            return $this->resumeOtpPayment($order, $payer, $method, $callbackUrl, $phone, $otp, $sessionId, $redirectUrl);
        }

        // Idempotency: if the client retries the exact same tap, return the existing pending payment
        // rather than creating a duplicate. The key is a client-generated UUID per button press.
        if ($idempotencyKey !== null) {
            $existing = Payment::where('order_id', $order->id)
                ->where('type', $type)
                ->where('idempotency_key', $idempotencyKey)
                ->first();

            if ($existing !== null) {
                return $existing;
            }
        }

        $this->expireStalePendingPayments($order, $type);

        // Resume-or-restart: if there's still a recent pending row
        // for this (order, type, payer) from a prior attempt that
        // the client abandoned / timed out at the gateway, hand
        // back the existing checkout URL instead of erroring out on
        // the unique-index. Lets the client pick up where they
        // left off without waiting for the 6-min stale sweep.
        $resumable = $this->findResumablePending($order, $type, $payer, $scheduleItemId);
        if ($resumable !== null) {
            return $resumable;
        }

        // Skip the deposit-before-balance gate when paying a specific
        // installment: clients can pay any owed section in any order
        // (e.g. settle the delivery installment up front, or skip
        // ahead of a partial-paid deposit).
        $this->validatePaymentInitiation($order, $payer, $type, $scheduleItemId !== null);

        // Per-installment payment: when the FE targets a specific
        // schedule item, the amount comes from that item's remaining
        // balance instead of the legacy deposit/balance bucket. Lets
        // the client pay sections one at a time without being forced
        // to settle the full balance after the first installment.
        if ($scheduleItemId !== null) {
            $amount = $this->amountOwedOnScheduleItem($order, $scheduleItemId);
        } else {
            $summary = $order->payment_summary;
            $amount = match ($type) {
                PaymentType::Deposit => $summary['deposit_owed'],
                PaymentType::Balance => $summary['balance_owed'],
                default => throw ValidationException::withMessages([
                    'type' => ['Invalid payment type for initiation.'],
                ]),
            };
        }

        if ($amount <= 0) {
            throw ValidationException::withMessages([
                'payment' => [ucfirst($type->value).' has already been fully paid.'],
            ]);
        }

        $reference = $this->generateReference($order->id);
        $phone = preg_replace('/[^0-9]/', '', $payer->phone ?? '');
        $email = $payer->email ?? "{$phone}@".config('app.fallback_customer_email_domain');

        // Surcharge: customer pays link.amount + Nidlo margin. The
        // gateway adds its own deposit fee on top at checkout; we
        // don't model it. Designer is paid `amount` (base) so the
        // margin funds the gateway's withdrawal fee + platform spread.
        $surcharge = $this->surchargeService->calculate(
            linkAmountPesewas: $amount,
            countryCode: $payer->country_code ?? config('app.default_country_code', 'GH'),
            designerId: $order->designer_id,
        );
        $totalCharged = $surcharge['totalChargedPesewas'];

        $initiationData = new PaymentInitiationData(
            reference: $reference,
            amountInPesewas: $totalCharged,
            currency: 'GHS',
            method: $method,
            callbackUrl: $callbackUrl,
            redirectUrl: $redirectUrl,
            email: $email,
            phone: $phone,
            description: "Nidlo {$type->value} for order",
            metadata: [
                'order_id' => $order->id,
                'payment_type' => $type->value,
                'payer_id' => $payer->id,
            ],
        );

        // Create payment record inside a SAVEPOINT so a partial-
        // unique-index violation rolls back ONLY the INSERT - not
        // whatever transaction the caller may already be in (e.g.
        // a test wrapper). Without the savepoint, Postgres aborts
        // the entire enclosing transaction on 23505 and every
        // subsequent statement errors with `current transaction is
        // aborted`. (BE-H4 race closer: index
        // `payments_one_pending_per_phase` blocks two concurrent
        // initiate calls from creating duplicate pending rows for
        // the same (order, type). SQLSTATE 23505 = unique_violation.)
        try {
            $payment = DB::transaction(fn () => Payment::create([
                'order_id' => $order->id,
                'payer_id' => $payer->id,
                'schedule_item_id' => $scheduleItemId,
                'amount' => $amount,
                'nidlo_margin_pesewas' => $surcharge['nidloMarginPesewas'],
                'total_charged_pesewas' => $totalCharged,
                'currency' => 'GHS',
                'type' => $type,
                'method' => $method,
                'status' => PaymentStatus::Pending,
                'reference' => $reference,
                'idempotency_key' => $idempotencyKey,
                'provider' => $this->gatewayManager->primaryProvider(),
            ]));
        } catch (QueryException $e) {
            if ($e->getCode() === '23505') {
                Log::info('Concurrent initiate caught by partial unique index', [
                    'order_id' => $order->id,
                    'type' => $type->value,
                    'reference' => $reference,
                ]);

                throw ValidationException::withMessages([
                    'payment' => [
                        'A payment for this order is already in progress. '
                        .'Please wait for the previous attempt to complete or expire.',
                    ],
                ]);
            }

            throw $e;
        }

        // The row exists before the gateway is called, so a webhook for this
        // reference always finds it and a duplicate initiate is stopped by
        // the unique index before any checkout is created.
        $response = $this->gatewayManager->initializePayment($initiationData);

        if (! $response->success) {
            $payment->update([
                'provider' => $response->provider,
                'status' => PaymentStatus::Failed,
                'metadata' => ['error' => $response->message],
            ]);

            throw ValidationException::withMessages([
                'payment' => [$this->friendlyGatewayError($response->message)],
            ]);
        }

        // Handle Moolre OTP requirement (first-time payer)
        if ($response->requiresOtp) {
            $payment->update([
                'provider' => $response->provider,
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
            'provider' => $response->provider,
            'provider_reference' => $response->providerReference,
            'provider_status' => $response->providerStatus,
            'metadata' => [
                'authorization_url' => $response->authorizationUrl,
            ],
        ]);

        return $payment->refresh();
    }

    /**
     * Slice 3b: anonymous pay-by-link initiation.
     *
     * Mirrors initiatePayment but accepts a PaymentLink instead of a
     * User payer. The amount is frozen on the link itself, so we don't
     * recompute from payment_summary; the link captured that at issue
     * time. The Payment row carries payment_link_id so markPaymentSuccess
     * can flip the link to `used` when the gateway confirms.
     *
     * @throws ValidationException
     */
    public function initiateByLink(
        PaymentLink $link,
        PaymentMethod $method,
        string $callbackUrl,
        ?string $phone = null,
        ?string $idempotencyKey = null,
        ?string $redirectUrl = null,
    ): Payment {
        if ($link->status !== PaymentLinkStatus::Active) {
            throw ValidationException::withMessages([
                'token' => ['This payment link is no longer active.'],
            ]);
        }

        if ($idempotencyKey !== null) {
            $existing = Payment::query()
                ->where('payment_link_id', $link->id)
                ->where('idempotency_key', $idempotencyKey)
                ->first();
            if ($existing !== null) {
                return $existing;
            }
        }

        $order = $link->order;
        if ($order === null) {
            throw ValidationException::withMessages([
                'token' => ['This link is no longer attached to an order.'],
            ]);
        }
        $this->assertOrderAcceptsPayments($order);

        // Sweep any stale pending attempt on this same link before we
        // try to insert a fresh one. Mirrors the (order, type) sweep
        // used by the in-app flow but keyed on payment_link_id so a
        // network blip on a previous open doesn't permanently block
        // the user from retrying.
        $this->expireStalePendingLinkPayments($link);

        // Resume-or-restart: if a fresh-enough pending row still
        // exists post-sweep, hand back its checkout URL so the
        // visitor can re-enter the same hosted page.
        $resumable = $this->findResumableLinkPending($link);
        if ($resumable !== null) {
            return $resumable;
        }

        $reference = $this->generateReference($order->id);
        $cleanPhone = preg_replace('/[^0-9]/', '', $phone ?? '');

        // Gateway requires a syntactically valid, deliverable-looking
        // email. The anonymous payer's email is unknown (we don't
        // collect it), so fall back through: order's client email,
        // then the platform's outbound address. The phone-derived
        // form uses the FROM-address domain (not the RFC2606 reserved
        // ".invalid" TLD - real gateway validators reject it).
        $fromAddress = (string) config('mail.from.address', 'noreply@nidlo.com');
        $fromDomain = str_contains($fromAddress, '@')
            ? substr($fromAddress, (int) strpos($fromAddress, '@') + 1)
            : 'nidlo.com';
        $email = $order->client?->email
            ?? ($cleanPhone !== '' ? $cleanPhone.'@'.$fromDomain : $fromAddress);

        $baseAmount = (int) $link->amount_pesewas;
        $surcharge = $this->surchargeService->calculate(
            linkAmountPesewas: $baseAmount,
            countryCode: $order->client?->country_code
                ?? config('app.default_country_code', 'GH'),
            designerId: $order->designer_id,
        );
        $totalCharged = $surcharge['totalChargedPesewas'];

        $initiationData = new PaymentInitiationData(
            reference: $reference,
            amountInPesewas: $totalCharged,
            currency: 'GHS',
            method: $method,
            callbackUrl: $callbackUrl,
            email: $email,
            phone: $cleanPhone,
            description: "Nidlo {$link->label}",
            metadata: [
                'order_id' => $order->id,
                'payment_link_id' => $link->id,
                'anonymous_payer' => true,
            ],
            redirectUrl: $redirectUrl,
        );

        try {
            $payment = DB::transaction(fn () => Payment::create([
                'order_id' => $order->id,
                'payer_id' => null,
                'payment_link_id' => $link->id,
                'amount' => $baseAmount,
                'nidlo_margin_pesewas' => $surcharge['nidloMarginPesewas'],
                'total_charged_pesewas' => $totalCharged,
                'currency' => 'GHS',
                'type' => PaymentType::Balance,
                'method' => $method,
                'status' => PaymentStatus::Pending,
                'reference' => $reference,
                'idempotency_key' => $idempotencyKey,
                'provider' => $this->gatewayManager->primaryProvider(),
            ]));
        } catch (QueryException $e) {
            if ($e->getCode() === '23505') {
                Log::info('Concurrent link initiate caught by unique index', [
                    'payment_link_id' => $link->id,
                    'reference' => $reference,
                ]);

                throw ValidationException::withMessages([
                    'payment' => ['A payment for this link is already in progress. Please wait.'],
                ]);
            }

            throw $e;
        }

        // The row exists before the gateway is called, so a webhook for this
        // reference always finds it and a duplicate initiate is stopped by
        // the unique index before any checkout is created.
        $response = $this->gatewayManager->initializePayment($initiationData);

        if (! $response->success) {
            $payment->update([
                'provider' => $response->provider,
                'status' => PaymentStatus::Failed,
                'metadata' => ['error' => $response->message],
            ]);

            throw ValidationException::withMessages([
                'payment' => [$this->friendlyGatewayError($response->message)],
            ]);
        }

        // Hosted-link flow: Moolre's POS page handles MoMo, card, OTP,
        // and PIN entry. The FE redirects the payer to authorization_url
        // and the webhook closes the Payment row out from
        // markPaymentSuccess when the customer approves.
        $payment->update([
            'provider' => $response->provider,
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
        ?string $redirectUrl = null,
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

        // M-5 - server-side OTP-session expiry guard. The Moolre OTP is
        // valid for 5 minutes; if the user paused on the OTP screen and
        // came back later, fail fast with a clear message rather than
        // forwarding a stale OTP to the gateway (which would respond
        // with an opaque "OTP expired" error). 6-min window matches the
        // stale-pending sweep in expireStalePendingPayments.
        if ($payment->created_at !== null && $payment->created_at->lt(now()->subMinutes(6))) {
            $payment->update([
                'status' => PaymentStatus::Failed,
                'provider_status' => 'expired',
            ]);

            throw ValidationException::withMessages([
                'payment' => ['That OTP session has expired. Please start a new payment.'],
            ]);
        }

        $phone = preg_replace('/[^0-9]/', '', $payer->phone ?? '');
        $email = $payer->email ?? "{$phone}@".config('app.fallback_customer_email_domain');

        $initiationData = new PaymentInitiationData(
            reference: $payment->reference,
            // The surcharge is part of what the payer owes; charging only the
            // base amount here silently waived it on OTP-verified payments.
            amountInPesewas: $payment->total_charged_pesewas ?: $payment->amount,
            currency: 'GHS',
            method: $method,
            callbackUrl: $callbackUrl,
            redirectUrl: $redirectUrl,
            email: $email,
            phone: $phone,
            otp: $otp,
            sessionId: $sessionId,
            description: 'Nidlo payment OTP verification',
            metadata: [
                'order_id' => $order->id,
                'payment_type' => $payment->type->value,
                'payer_id' => $payer->id,
            ],
        );

        // OTP is Moolre-only - call Moolre directly
        $gateway = $this->gatewayManager->gateway(PaymentProvider::Moolre);
        $response = $gateway->initializePayment($initiationData);

        if (! $response->success) {
            $payment->update([
                'metadata' => array_merge($payment->metadata ?? [], [
                    'otp_error' => $response->message,
                ]),
            ]);

            throw ValidationException::withMessages([
                'payment' => [$this->friendlyGatewayError($response->message)],
            ]);
        }

        $merged = array_merge($payment->metadata ?? [], [
            'otp_verified' => true,
            'authorization_url' => $response->authorizationUrl,
        ]);
        unset($merged['requires_otp']);

        $payment->update([
            'provider_reference' => $response->providerReference,
            'provider_status' => $response->providerStatus,
            'session_id' => null,
            'metadata' => $merged,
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
                if (! $this->reportedAmountMatches($payment, $response->data)) {
                    return $payment->refresh();
                }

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
     *
     * Idempotent on the provider event_id, and rejects out-of-order
     * transitions (e.g. a stale `success` arriving after a `failed` was
     * already applied). Both Paystack and Moolre can re-deliver, sometimes
     * out of order - without these guards a single replay could re-credit
     * the designer's wallet via the instant-payout listener.
     */
    public function handlePaymentSuccess(string $reference, array $data): ?Payment
    {
        $payment = Payment::where('reference', $reference)->first();

        if ($payment === null) {
            Log::warning('Webhook: payment not found', ['reference' => $reference]);

            return null;
        }

        if ($this->isReplayOfAppliedEvent($payment, $data)) {
            return $payment;
        }

        if ($payment->isSuccess()) {
            return $this->recordAppliedEvent($payment, $data);
        }

        if (! $this->canTransition($payment->status, PaymentStatus::Success)) {
            // BE-NIDLO-PAY-M2 - late success on a payment we already swept as
            // expired. The user completed the USSD push / OTP flow AFTER our
            // 6-min stale-pending sweep gave up, so the gateway debited them
            // but we won't credit the order. Auto-refund the gateway charge
            // so the user gets their money back instead of a silent loss.
            if ($this->wasLocallyExpired($payment)) {
                return $this->autoRefundLateSuccess($payment, $data);
            }

            Log::warning('Webhook: rejected out-of-order success transition', [
                'reference' => $reference,
                'current_status' => $payment->status->value,
                'event_id' => $this->extractProviderEventId($data),
            ]);

            return $payment;
        }

        if (! $this->reportedAmountMatches($payment, $data)) {
            return $payment->refresh();
        }

        return $this->markPaymentSuccess($payment, $data);
    }

    /**
     * A success report only completes the payment when the amount and
     * currency the gateway says it collected are what we asked for: a
     * tampered checkout or a provider-side change must not mark a smaller
     * charge as the full deposit. Fields the gateway omits are not checked.
     * A mismatch leaves the payment pending and flags it for ops.
     *
     * @param  array<string, mixed>  $data
     */
    private function reportedAmountMatches(Payment $payment, array $data): bool
    {
        $expected = (int) ($payment->total_charged_pesewas ?: $payment->amount);

        $reported = null;
        if (isset($data['amount']) && is_numeric($data['amount'])) {
            // Paystack reports pesewas; Moolre reports cedis with decimals.
            $reported = $payment->provider === PaymentProvider::Moolre
                ? (int) round(((float) $data['amount']) * 100)
                : (int) $data['amount'];
        }

        $currency = isset($data['currency']) && is_string($data['currency'])
            ? strtoupper($data['currency'])
            : null;

        $amountOk = $reported === null || $reported === $expected;
        $currencyOk = $currency === null || $currency === strtoupper((string) $payment->currency);

        if ($amountOk && $currencyOk) {
            return true;
        }

        Log::error('Payment success rejected: amount or currency mismatch', [
            'payment_id' => $payment->id,
            'expected_pesewas' => $expected,
            'reported_pesewas' => $reported,
            'expected_currency' => $payment->currency,
            'reported_currency' => $currency,
        ]);

        $payment->update([
            'metadata' => array_merge($payment->metadata ?? [], [
                'needs_review' => true,
                'amount_mismatch' => [
                    'expected_pesewas' => $expected,
                    'reported_pesewas' => $reported,
                    'reported_currency' => $currency,
                    'at' => now()->toIso8601String(),
                ],
            ]),
        ]);

        return false;
    }

    /**
     * Process a failed payment (from webhook).
     *
     * Same status-machine + event-id guards as handlePaymentSuccess.
     */
    public function handlePaymentFailed(string $reference, array $data): ?Payment
    {
        $payment = Payment::where('reference', $reference)->first();

        if ($payment === null) {
            Log::warning('Webhook: payment not found', ['reference' => $reference]);

            return null;
        }

        if ($this->isReplayOfAppliedEvent($payment, $data)) {
            return $payment;
        }

        if ($payment->isFailed()) {
            return $this->recordAppliedEvent($payment, $data);
        }

        if (! $this->canTransition($payment->status, PaymentStatus::Failed)) {
            Log::warning('Webhook: rejected out-of-order failed transition', [
                'reference' => $reference,
                'current_status' => $payment->status->value,
                'event_id' => $this->extractProviderEventId($data),
            ]);

            return $payment;
        }

        return $this->markPaymentFailed($payment, $data);
    }

    /**
     * Refund a successful payment through the gateway that took it. A null
     * amount refunds everything the payer was charged; a partial amount is
     * capped at that. Moolre has no refund API, so the money is sent back
     * to the payer's MoMo number with a transfer.
     *
     * The payment becomes Refunded only when the gateway confirms. An
     * unknown outcome is held as a processing attempt and never resent.
     */
    public function initiateRefund(Payment $payment, ?int $amountInPesewas = null): Payment
    {
        if (! $payment->isSuccess()) {
            Log::warning('Attempted refund on non-successful payment', [
                'payment_id' => $payment->id,
                'status' => $payment->status->value,
            ]);

            return $payment;
        }

        if ($payment->refundIsProcessing()) {
            Log::info('Refund already in progress; not resending', ['payment_id' => $payment->id]);

            return $payment;
        }

        $amount = min($amountInPesewas ?? $payment->refundableAmount(), $payment->refundableAmount());

        $response = $payment->provider === PaymentProvider::Moolre
            ? $this->refundByTransfer($payment, $amount)
            : $this->gatewayManager->initiateRefund(
                $payment->provider,
                $payment->reference,
                $amountInPesewas === null ? null : $amount,
            );

        if ($response->outcomeUnknown || ($response->success && $response->providerStatus === 'pending')) {
            $this->recordRefundAttempt($payment, 'processing', $amount, $response->message);

            Log::warning('Refund outcome unknown; held for finance to confirm', [
                'payment_id' => $payment->id,
            ]);

            return $payment->refresh();
        }

        if ($response->success) {
            $payment->update([
                'status' => PaymentStatus::Refunded,
                'refunded_at' => now(),
                'metadata' => array_merge($payment->metadataWithoutRefundAttempt(), [
                    'refund' => $response->data,
                    'refunded_amount_pesewas' => $amount,
                ]),
            ]);

            $this->dispatchPaymentStatusChanged($payment->refresh());

            return $payment;
        }

        $this->recordRefundAttempt($payment, 'failed', $amount, $response->message);

        Log::error('Refund failed', [
            'payment_id' => $payment->id,
            'provider' => $payment->provider->value,
            'message' => $response->message,
        ]);

        return $payment->refresh();
    }

    /**
     * Finance confirmed a processing refund reached the payer.
     */
    public function confirmRefundSent(Payment $payment): Payment
    {
        if (! $payment->refundIsProcessing()) {
            return $payment;
        }

        $amount = (int) ($payment->refundAttempt()['amount'] ?? $payment->refundableAmount());
        $payment->update([
            'status' => PaymentStatus::Refunded,
            'refunded_at' => now(),
            'metadata' => array_merge($payment->metadataWithoutRefundAttempt(), ['refunded_amount_pesewas' => $amount]),
        ]);

        $this->dispatchPaymentStatusChanged($payment->refresh());

        return $payment;
    }

    /**
     * Finance confirmed a processing refund never reached the payer, so a
     * new attempt is allowed.
     */
    public function markRefundNotSent(Payment $payment): Payment
    {
        if (! $payment->refundIsProcessing()) {
            return $payment;
        }

        $attempt = $payment->refundAttempt();
        $this->recordRefundAttempt($payment, 'failed', (int) ($attempt['amount'] ?? 0), 'Confirmed not sent by finance.');

        return $payment->refresh();
    }

    /**
     * Settle a processing refund from the gateway's transfer callback.
     */
    public function settleRefundTransfer(string $reference, bool $sent): ?Payment
    {
        $payment = Payment::query()->where('metadata->refund_attempt->reference', $reference)->first();

        if ($payment === null) {
            Log::warning('Refund transfer callback for unknown reference', ['reference' => $reference]);

            return null;
        }

        return $sent ? $this->confirmRefundSent($payment) : $this->markRefundNotSent($payment);
    }

    /**
     * Send a Moolre refund as a MoMo transfer to the number that paid. The
     * attempt is stored as processing before the call, so a crash mid-call
     * leaves it held for finance instead of being sent a second time.
     */
    private function refundByTransfer(Payment $payment, int $amount): GatewayResponse
    {
        $payerNumber = $payment->metadata['payer_msisdn'] ?? null;

        if (! is_string($payerNumber) || $payerNumber === '') {
            return GatewayResponse::failed(
                $payment->provider,
                'No MoMo number was recorded for this payment, so it must be refunded from the Moolre dashboard.',
            );
        }

        $reference = 'REFUND-'.Str::lower((string) Str::ulid());
        $this->recordRefundAttempt($payment, 'processing', $amount, 'Transfer sent.', $reference);

        return $this->gatewayManager->transferFor(
            $payment->provider,
            $reference,
            $amount,
            $payerNumber,
            MomoNetwork::fromPhone($payerNumber)->value,
            $payment->payer?->full_name ?? 'Nidlo customer',
            'Nidlo refund',
        );
    }

    private function recordRefundAttempt(
        Payment $payment,
        string $status,
        int $amount,
        string $message,
        ?string $reference = null,
    ): void {
        $previous = $payment->refundAttempt() ?? [];

        $payment->update([
            'metadata' => array_merge($payment->metadata ?? [], [
                'refund_attempt' => [
                    'status' => $status,
                    'reference' => $reference ?? ($previous['reference'] ?? null),
                    'amount' => $amount,
                    'message' => $message,
                    'at' => now()->toIso8601String(),
                ],
            ]),
        ]);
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
            // Don't overwrite if a prior `initiateRefund` already stamped one.
            'refunded_at' => $payment->refunded_at ?? now(),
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
    /**
     * Cancelled, declined and paused orders take no new money: a payment
     * there would have to be refunded by hand.
     */
    private function assertOrderAcceptsPayments(Order $order): void
    {
        if (in_array($order->status, [OrderStatus::Cancelled, OrderStatus::Declined, OrderStatus::Paused], true)) {
            throw ValidationException::withMessages([
                'order' => ['This order is not accepting payments right now.'],
            ]);
        }
    }

    private function validatePaymentInitiation(Order $order, User $payer, PaymentType $type, bool $perInstallment = false): void
    {
        $this->assertOrderAcceptsPayments($order);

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

        // Per-installment payments bypass the deposit/balance ordering
        // gates entirely - the amount-owed check on the installment
        // itself is what enforces "already paid" cases.
        if ($perInstallment) {
            return;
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
                'metadata' => $this->mergeMetadata($payment, $data, [
                    'gateway_response' => $data['gateway_response'] ?? null,
                    'channel' => $data['channel'] ?? null,
                    'ip_address' => $data['ip_address'] ?? null,
                    'transaction_id' => $data['transactionid'] ?? null,
                    'third_party_ref' => $data['thirdpartyref'] ?? null,
                    'payer_msisdn' => $data['payer'] ?? ($payment->metadata['payer_msisdn'] ?? null),
                ]),
            ]);

            // Slice 3b: a Payment that originated from a shareable link
            // closes that link on the same write. Active -> Used so any
            // late opens of the same URL render the "already paid" state.
            if ($payment->payment_link_id !== null) {
                PaymentLink::query()
                    ->where('id', $payment->payment_link_id)
                    ->where('status', PaymentLinkStatus::Active)
                    ->update([
                        'status' => PaymentLinkStatus::Used,
                        'used_at' => now(),
                        'payment_id' => $payment->id,
                    ]);
            }
        });

        $this->dispatchPaymentStatusChanged($payment->refresh());

        return $payment->refresh();
    }

    private function markPaymentFailed(Payment $payment, array $data): Payment
    {
        $payment->update([
            'status' => PaymentStatus::Failed,
            'provider_status' => $data['status'] ?? ($data['txstatus'] ?? 'failed'),
            'metadata' => $this->mergeMetadata($payment, $data, [
                'gateway_response' => $data['gateway_response'] ?? null,
            ]),
        ]);

        $this->dispatchPaymentStatusChanged($payment->refresh());

        return $payment->refresh();
    }

    /**
     * Pull the gateway-supplied event identifier from a webhook payload.
     * Paystack: `data.id`. Moolre: `transactionid`. Falls back to nothing
     * (legacy tests / unsigned data); legacy paths still work because the
     * status-machine guard catches replays, just less precisely.
     *
     * @param  array<string, mixed>  $data
     */
    private function extractProviderEventId(array $data): ?string
    {
        if (isset($data['id']) && is_string($data['id'])) {
            return $data['id'];
        }

        if (isset($data['data']['id'])) {
            return (string) $data['data']['id'];
        }

        if (isset($data['transactionid']) && is_string($data['transactionid'])) {
            return $data['transactionid'];
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function isReplayOfAppliedEvent(Payment $payment, array $data): bool
    {
        $eventId = $this->extractProviderEventId($data);
        if ($eventId === null) {
            return false;
        }

        $applied = $payment->metadata['applied_event_ids'] ?? [];

        return is_array($applied) && in_array($eventId, $applied, true);
    }

    /**
     * Merge new gateway data into metadata + record the event_id for replay
     * protection. Returns the merged array for the caller to persist.
     *
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $patch
     * @return array<string, mixed>
     */
    private function mergeMetadata(Payment $payment, array $data, array $patch): array
    {
        $metadata = array_merge($payment->metadata ?? [], $patch);

        $eventId = $this->extractProviderEventId($data);
        if ($eventId !== null) {
            $applied = $metadata['applied_event_ids'] ?? [];
            if (! is_array($applied)) {
                $applied = [];
            }
            if (! in_array($eventId, $applied, true)) {
                $applied[] = $eventId;
            }
            $metadata['applied_event_ids'] = $applied;
        }

        return $metadata;
    }

    /**
     * Append the event_id to applied_event_ids without changing status.
     * Used when a duplicate/late event arrives for an already-final payment
     * - we record that we saw it so future replays are short-circuited
     * cheaply.
     *
     * @param  array<string, mixed>  $data
     */
    private function recordAppliedEvent(Payment $payment, array $data): Payment
    {
        $eventId = $this->extractProviderEventId($data);
        if ($eventId === null) {
            return $payment;
        }

        $payment->update([
            'metadata' => $this->mergeMetadata($payment, $data, []),
        ]);

        return $payment->refresh();
    }

    private function canTransition(PaymentStatus $from, PaymentStatus $to): bool
    {
        return match ([$from, $to]) {
            [PaymentStatus::Pending, PaymentStatus::Success],
            [PaymentStatus::Pending, PaymentStatus::Failed],
            [PaymentStatus::Success, PaymentStatus::Refunded] => true,
            default => false,
        };
    }

    /**
     * Mark stale pending payments as expired/failed so they don't block new attempts.
     * Payments older than 6 minutes are considered stale - this aligns with
     * the frontend MoMo polling window (5 min) plus a 1-min grace buffer so
     * a payment can't flip to "Failed" while the user is still polling.
     *
     * BE-NIDLO-PAY-M2 - `provider_status='expired'` is the load-bearing marker
     * that distinguishes "we gave up locally" from "the gateway told us it
     * failed". The auto-refund branch in handlePaymentSuccess keys on this
     * exact value to detect a late completion that should be refunded rather
     * than silently retained.
     */
    private function expireStalePendingPayments(Order $order, PaymentType $type): void
    {
        $order->payments()
            ->where('type', $type)
            ->where('status', PaymentStatus::Pending)
            ->whereNull('payment_link_id')
            ->where('created_at', '<', now()->subMinutes(6))
            ->update([
                'status' => PaymentStatus::Failed,
                'provider_status' => 'expired',
            ]);
    }

    /**
     * Find a pending payment row the same payer can RESUME instead
     * of being forced to wait for the 6-min stale sweep. The typical
     * trigger: the gateway timed out / the client cancelled the
     * checkout page and re-tapped the Pay button. As long as we have
     * an authorization_url stored, we can hand it back so they
     * re-enter the same hosted checkout.
     *
     * Returns null when there's no resumable row (no auth URL stored,
     * or the prior attempt was permanently failed already).
     */
    private function findResumablePending(
        Order $order,
        PaymentType $type,
        User $payer,
        ?string $scheduleItemId,
    ): ?Payment {
        $query = Payment::query()
            ->where('order_id', $order->id)
            ->where('type', $type)
            ->where('status', PaymentStatus::Pending)
            ->where('payer_id', $payer->id)
            ->whereNull('payment_link_id');

        // Tighter match when the new request targets a specific
        // installment - only the same installment is resumable.
        if ($scheduleItemId !== null) {
            $query->where('schedule_item_id', $scheduleItemId);
        }

        $pending = $query->latest()->first();
        if ($pending === null) {
            return null;
        }

        $authUrl = $pending->metadata['authorization_url'] ?? null;
        if ($authUrl === null) {
            // Pending row exists but never got a checkout URL (gateway
            // init failed mid-flight, or OTP-only flow). Mark it
            // abandoned so the new INSERT can take its slot - we
            // can't resume what doesn't have a URL.
            $pending->update([
                'status' => PaymentStatus::Failed,
                'provider_status' => 'abandoned',
                'metadata' => array_merge($pending->metadata ?? [], [
                    'abandoned_reason' => 'No authorization_url; replaced by fresh attempt.',
                ]),
            ]);

            return null;
        }

        return $pending;
    }

    /**
     * Link counterpart to findResumablePending. Anonymous payers don't
     * have a payer_id we can key on, so the lookup is link-scoped:
     * one PaymentLink can only have one in-flight pending attempt at
     * a time, and if it has an auth URL the next visitor resumes it.
     */
    private function findResumableLinkPending(PaymentLink $link): ?Payment
    {
        $pending = Payment::query()
            ->where('payment_link_id', $link->id)
            ->where('status', PaymentStatus::Pending)
            ->latest()
            ->first();

        if ($pending === null) {
            return null;
        }

        $authUrl = $pending->metadata['authorization_url'] ?? null;
        if ($authUrl === null) {
            $pending->update([
                'status' => PaymentStatus::Failed,
                'provider_status' => 'abandoned',
                'metadata' => array_merge($pending->metadata ?? [], [
                    'abandoned_reason' => 'No authorization_url; replaced by fresh attempt.',
                ]),
            ]);

            return null;
        }

        return $pending;
    }

    /**
     * Link-driven counterpart to expireStalePendingPayments. Keyed on
     * payment_link_id (not (order, type)) so a stale anonymous-pay
     * attempt doesn't block a fresh one from the same client opening
     * the link a second time after a network blip.
     */
    private function expireStalePendingLinkPayments(PaymentLink $link): void
    {
        Payment::query()
            ->where('payment_link_id', $link->id)
            ->where('status', PaymentStatus::Pending)
            ->where('created_at', '<', now()->subMinutes(6))
            ->update([
                'status' => PaymentStatus::Failed,
                'provider_status' => 'expired',
            ]);
    }

    private function wasLocallyExpired(Payment $payment): bool
    {
        return $payment->isFailed() && $payment->provider_status === 'expired';
    }

    /**
     * BE-NIDLO-PAY-M2 - handle a late success webhook for a payment we
     * already swept as expired. The gateway debited the user; we won't
     * credit the order. Refund the gateway charge so the user is whole.
     *
     * Status stays Failed (we don't fold this back into the live order
     * flow) and PaymentStatusChanged is NOT dispatched (so the instant-
     * payout listener can't accidentally fire for a charge we're rolling
     * back). The audit trail lives in `metadata.late_success_auto_refund`
     * so finance can reconcile.
     *
     * @param  array<string, mixed>  $data
     */
    private function autoRefundLateSuccess(Payment $payment, array $data): Payment
    {
        $eventId = $this->extractProviderEventId($data);

        Log::warning('Late success webhook on locally-expired payment - auto-refunding', [
            'payment_id' => $payment->id,
            'reference' => $payment->reference,
            'provider' => $payment->provider->value,
            'event_id' => $eventId,
            'amount_pesewas' => $payment->amount,
        ]);

        if ($payment->provider === PaymentProvider::Moolre && isset($data['payer'])) {
            $payment->update(['metadata' => array_merge($payment->metadata ?? [], ['payer_msisdn' => $data['payer']])]);
        }

        $response = $payment->provider === PaymentProvider::Moolre
            ? $this->refundByTransfer($payment, $payment->refundableAmount())
            : $this->gatewayManager->initiateRefund($payment->provider, $payment->reference);

        if ($response->success && ! $response->outcomeUnknown && $response->providerStatus !== 'pending') {
            $payment->update(['metadata' => $payment->metadataWithoutRefundAttempt()]);
        } elseif (! $response->success && ! $response->outcomeUnknown) {
            $this->recordRefundAttempt($payment, 'failed', $payment->refundableAmount(), $response->message);
        }

        if (! $response->success) {
            Log::error('Auto-refund of late-success payment failed - manual intervention required', [
                'payment_id' => $payment->id,
                'reference' => $payment->reference,
                'provider' => $payment->provider->value,
                'event_id' => $eventId,
                'gateway_message' => $response->message,
            ]);
        }

        $payment->update([
            'metadata' => $this->mergeMetadata($payment, $data, [
                'late_success_auto_refund' => [
                    'triggered_at' => now()->toIso8601String(),
                    'event_id' => $eventId,
                    'refund_succeeded' => $response->success,
                    'gateway_message' => $response->message,
                ],
            ]),
        ]);

        return $payment->refresh();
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

    /**
     * Compute the remaining owed amount on a specific schedule
     * installment. The item's expected pesewas minus any successful
     * payments already attributed to that item.
     *
     * @throws ValidationException when the item doesn't belong to
     *                             the order or has already been fully paid.
     */
    private function amountOwedOnScheduleItem(Order $order, string $scheduleItemId): int
    {
        $item = \App\Models\PaymentScheduleItem::query()
            ->where('id', $scheduleItemId)
            ->where('order_id', $order->id)
            ->first();

        if ($item === null) {
            throw ValidationException::withMessages([
                'scheduleItemId' => ['That installment is not part of this order.'],
            ]);
        }

        $expected = $item->resolvePesewas((int) $order->confirmed_price);

        $alreadyPaid = (int) Payment::query()
            ->where('order_id', $order->id)
            ->where('schedule_item_id', $scheduleItemId)
            ->where('status', PaymentStatus::Success)
            ->sum('amount');

        return max($expected - $alreadyPaid, 0);
    }

    private function generateReference(string $orderId): string
    {
        $shortId = substr($orderId, 0, 8);
        $micro = str_replace('.', '', (string) microtime(true));
        $rand = substr(md5((string) mt_rand()), 0, 4);

        return 'NIDLO-'.$shortId.'-'.$micro.$rand;
    }

    /**
     * Translate a raw gateway error message into a user-safe one. The full
     * raw message still lands in the payment's `metadata.error` for ops
     * triage; only the user-facing string is sanitised.
     *
     * Per S-13: never leak gateway codes ("Moolre API Error: INVALID_PHONE",
     * "cURL error 28: Operation timed out") to end users in production.
     */
    private function friendlyGatewayError(string $rawMessage): string
    {
        $needle = strtolower($rawMessage);

        return match (true) {
            str_contains($needle, 'invalid_phone') || str_contains($needle, 'invalid phone') => 'That phone number didn\'t look right to your provider. Double-check it and try again.',
            str_contains($needle, 'invalid email') || str_contains($needle, 'invalid_email') || str_contains($needle, 'email is required') => 'Couldn\'t prepare the payment session. Please try again in a moment.',
            str_contains($needle, 'insufficient') => 'Your mobile money balance is too low for this payment. Top up and try again.',
            str_contains($needle, 'invalid_otp') || str_contains($needle, 'incorrect otp') => 'That OTP code didn\'t match. Check the code your provider sent and try again.',
            str_contains($needle, 'expired') => 'That payment session has expired. Please start the payment over.',
            str_contains($needle, 'timeout') || str_contains($needle, 'timed out') => 'The payment service is slow to respond right now. Please try again in a moment.',
            str_contains($needle, 'declined') || str_contains($needle, 'rejected') => 'Your bank or wallet declined the transaction. Try a different method or contact your provider.',
            str_contains($needle, 'duplicate') => 'A matching payment was already initiated. Please wait for it to complete or expire.',
            str_contains($needle, 'curl') || str_contains($needle, 'connection') || str_contains($needle, 'network') => 'We couldn\'t reach the payment service. Check your connection and try again.',
            default => 'We couldn\'t initiate that payment. Please try again, or pick a different payment method.',
        };
    }
}
