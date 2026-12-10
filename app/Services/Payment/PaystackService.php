<?php

declare(strict_types=1);

namespace App\Services\Payment;

use App\Enums\PaymentProvider;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class PaystackService implements PaymentGateway
{
    public function __construct(
        private readonly string $secretKey,
        private readonly string $baseUrl,
    ) {}

    public function provider(): PaymentProvider
    {
        return PaymentProvider::Paystack;
    }

    public function initializePayment(PaymentInitiationData $data): GatewayResponse
    {
        $metadata = array_filter(array_merge($data->metadata, [
            'mobile_money' => $data->method->isMomo() && $data->phone
                ? ['phone' => $data->phone, 'provider' => $data->method->paystackProvider()]
                : null,
        ]));

        // Paystack uses ONE URL field as the browser-return after
        // payment (with ?reference=X&trxref=Y appended). Its actual
        // server-to-server webhook is configured globally in the
        // Paystack dashboard, not per-transaction. Prefer the FE's
        // redirectUrl when set (link payments) so the browser lands on
        // the FE done page; fall back to callbackUrl for in-app flows
        // that pass their own return URL.
        $browserReturnUrl = $data->redirectUrl ?? $data->callbackUrl;

        return $this->initializeTransaction(
            email: $data->email ?? 'customer@'.config('app.fallback_customer_email_domain'),
            amountInPesewas: $data->amountInPesewas,
            reference: $data->reference,
            callbackUrl: $browserReturnUrl,
            channels: [$data->method->paystackChannel()],
            metadata: $metadata,
        );
    }

    public function checkStatus(string $reference): GatewayResponse
    {
        return $this->verifyTransaction($reference);
    }

    /**
     * @param  int|null  $amountInPesewas  Partial refund (null = full)
     */
    public function initiateRefund(string $reference, ?int $amountInPesewas = null): GatewayResponse
    {
        return $this->refundTransaction($reference, $amountInPesewas);
    }

    public function verifyWebhook(string $payload, string $signature): bool
    {
        return $this->verifyWebhookSignature($payload, $signature);
    }

    public function supportsMethod(string $method): bool
    {
        return in_array($method, ['card', 'momo_mtn', 'momo_vodafone', 'momo_airteltigo'], true);
    }

    /**
     * Transfer funds via Paystack.
     * Two-step: create transfer recipient, then initiate transfer.
     */
    public function initiateTransfer(
        string $reference,
        int $amountInPesewas,
        string $phone,
        string $network,
        string $name,
        string $description = '',
    ): GatewayResponse {
        try {
            // Step 1: Create transfer recipient
            $recipientResponse = Http::withToken($this->secretKey)
                ->timeout(30)
                ->post("{$this->baseUrl}/transferrecipient", [
                    'type' => 'mobile_money',
                    'name' => $name,
                    'account_number' => $phone,
                    'bank_code' => $this->paystackBankCode($network),
                    'currency' => 'GHS',
                ]);

            $recipientBody = $recipientResponse->json();

            if (! $recipientResponse->successful() || ! ($recipientBody['status'] ?? false)) {
                Log::warning('Paystack createTransferRecipient failed', [
                    'reference' => $reference,
                    'response' => $recipientBody,
                ]);

                return GatewayResponse::failed(
                    PaymentProvider::Paystack,
                    $recipientBody['message'] ?? 'Failed to create transfer recipient.',
                    $recipientBody ?? [],
                );
            }

            $recipientCode = $recipientBody['data']['recipient_code'] ?? '';

            // Step 2: Initiate transfer
            $transferResponse = Http::withToken($this->secretKey)
                ->timeout(30)
                ->post("{$this->baseUrl}/transfer", [
                    'source' => 'balance',
                    'amount' => $amountInPesewas,
                    'recipient' => $recipientCode,
                    'reference' => $reference,
                    'reason' => $description ?: 'Nidlo Payout',
                    'currency' => 'GHS',
                ]);

            $transferBody = $transferResponse->json();

            // A server error may come after Paystack accepted the transfer.
            if ($transferResponse->serverError()) {
                return GatewayResponse::unknown(
                    PaymentProvider::Paystack,
                    'Transfer status unknown.',
                    is_array($transferBody) ? $transferBody : [],
                );
            }

            if (! $transferResponse->successful() || ! ($transferBody['status'] ?? false)) {
                Log::warning('Paystack initiateTransfer failed', [
                    'reference' => $reference,
                    'response' => $transferBody,
                ]);

                return GatewayResponse::failed(
                    PaymentProvider::Paystack,
                    $transferBody['message'] ?? 'Transfer initiation failed.',
                    $transferBody ?? [],
                );
            }

            $data = $transferBody['data'] ?? [];

            return new GatewayResponse(
                success: true,
                message: $transferBody['message'] ?? 'Transfer initiated.',
                provider: PaymentProvider::Paystack,
                providerReference: $data['transfer_code'] ?? $data['reference'] ?? null,
                providerStatus: $data['status'] ?? 'pending',
                data: $data,
            );
        } catch (\Throwable $e) {
            Log::error('Paystack initiateTransfer exception', [
                'reference' => $reference,
                'error' => $e->getMessage(),
            ]);

            // Timeout or dropped connection: the transfer request may have
            // been received. Reconcile instead of resending.
            return GatewayResponse::unknown(
                PaymentProvider::Paystack,
                'Transfer status unknown.',
            );
        }
    }

    /**
     * Resolve a MoMo account via Paystack's Bank Resolve API.
     * Returns account_name and account_number on success.
     */
    public function resolveAccount(string $accountNumber, string $bankCode): GatewayResponse
    {
        try {
            $response = Http::withToken($this->secretKey)
                ->timeout(15)
                ->get("{$this->baseUrl}/bank/resolve", [
                    'account_number' => $accountNumber,
                    'bank_code' => $bankCode,
                ]);

            $body = $response->json();

            if (! $response->successful() || ! ($body['status'] ?? false)) {
                Log::warning('Paystack resolveAccount failed', [
                    'account_number' => $accountNumber,
                    'bank_code' => $bankCode,
                    'response' => $body,
                ]);

                return GatewayResponse::failed(
                    PaymentProvider::Paystack,
                    $body['message'] ?? 'Could not resolve account.',
                    $body ?? [],
                );
            }

            $data = $body['data'] ?? [];

            return new GatewayResponse(
                success: true,
                message: $body['message'] ?? 'Account resolved.',
                provider: PaymentProvider::Paystack,
                data: $data,
            );
        } catch (\Throwable $e) {
            Log::error('Paystack resolveAccount exception', [
                'account_number' => $accountNumber,
                'bank_code' => $bankCode,
                'error' => $e->getMessage(),
            ]);

            return GatewayResponse::failed(
                PaymentProvider::Paystack,
                'Account resolution service unavailable. Please try again.',
            );
        }
    }

    // ── Paystack-specific methods ───────────────────────────────

    /**
     * Initialize a transaction.
     *
     * @param  string  $email  Customer email (required by Paystack)
     * @param  int  $amountInPesewas  Amount in smallest currency unit
     * @param  string  $reference  Unique transaction reference
     * @param  string  $callbackUrl  URL to redirect after card payment
     * @param  array<string>  $channels  Payment channels
     * @param  array<string, mixed>  $metadata  Additional data
     */
    public function initializeTransaction(
        string $email,
        int $amountInPesewas,
        string $reference,
        string $callbackUrl,
        array $channels = ['card', 'mobile_money'],
        array $metadata = [],
    ): GatewayResponse {
        try {
            $payload = [
                'email' => $email,
                'amount' => $amountInPesewas,
                'reference' => $reference,
                'callback_url' => $callbackUrl,
                'currency' => config('paystack.currency', 'GHS'),
                'channels' => $channels,
            ];

            if (! empty($metadata)) {
                $payload['metadata'] = $metadata;
            }

            $response = Http::withToken($this->secretKey)
                ->timeout(30)
                ->post("{$this->baseUrl}/transaction/initialize", $payload);

            $body = $response->json();

            if (! $response->successful() || ! ($body['status'] ?? false)) {
                Log::warning('Paystack initializeTransaction failed', [
                    'reference' => $reference,
                    'status_code' => $response->status(),
                    'response' => $body,
                ]);

                return GatewayResponse::failed(
                    PaymentProvider::Paystack,
                    $body['message'] ?? 'Failed to initialize transaction',
                    $body ?? [],
                );
            }

            $data = $body['data'] ?? [];

            return new GatewayResponse(
                success: true,
                message: $body['message'] ?? 'Transaction initialized',
                provider: PaymentProvider::Paystack,
                authorizationUrl: $data['authorization_url'] ?? null,
                providerReference: $data['access_code'] ?? null,
                providerStatus: 'pending',
                data: $data,
            );
        } catch (\Throwable $e) {
            Log::error('Paystack initializeTransaction exception', [
                'reference' => $reference,
                'error' => $e->getMessage(),
            ]);

            return GatewayResponse::failed(
                PaymentProvider::Paystack,
                'Payment service unavailable. Please try again.',
            );
        }
    }

    /**
     * Verify a transaction by reference.
     */
    public function verifyTransaction(string $reference): GatewayResponse
    {
        try {
            $response = Http::withToken($this->secretKey)
                ->timeout(15)
                ->get("{$this->baseUrl}/transaction/verify/{$reference}");

            $body = $response->json();

            if (! $response->successful() || ! ($body['status'] ?? false)) {
                return GatewayResponse::failed(
                    PaymentProvider::Paystack,
                    $body['message'] ?? 'Verification failed',
                    $body ?? [],
                );
            }

            $data = $body['data'] ?? [];

            return new GatewayResponse(
                success: true,
                message: $body['message'] ?? 'Verification successful',
                provider: PaymentProvider::Paystack,
                providerReference: $data['reference'] ?? null,
                providerStatus: $data['status'] ?? null,
                data: $data,
            );
        } catch (\Throwable $e) {
            Log::error('Paystack verifyTransaction exception', [
                'reference' => $reference,
                'error' => $e->getMessage(),
            ]);

            return GatewayResponse::failed(
                PaymentProvider::Paystack,
                'Unable to verify payment. Please try again.',
            );
        }
    }

    /**
     * Initiate a refund for a transaction.
     */
    public function refundTransaction(string $transactionReference, ?int $amountInPesewas = null): GatewayResponse
    {
        try {
            $payload = ['transaction' => $transactionReference];

            if ($amountInPesewas !== null) {
                $payload['amount'] = $amountInPesewas;
            }

            $response = Http::withToken($this->secretKey)
                ->timeout(30)
                ->post("{$this->baseUrl}/refund", $payload);

            $body = $response->json();

            if (! $response->successful() || ! ($body['status'] ?? false)) {
                Log::warning('Paystack initiateRefund failed', [
                    'reference' => $transactionReference,
                    'response' => $body,
                ]);

                return GatewayResponse::failed(
                    PaymentProvider::Paystack,
                    $body['message'] ?? 'Refund initiation failed',
                    $body ?? [],
                );
            }

            return new GatewayResponse(
                success: true,
                message: $body['message'] ?? 'Refund initiated',
                provider: PaymentProvider::Paystack,
                data: $body['data'] ?? [],
            );
        } catch (\Throwable $e) {
            Log::error('Paystack initiateRefund exception', [
                'reference' => $transactionReference,
                'error' => $e->getMessage(),
            ]);

            return GatewayResponse::failed(
                PaymentProvider::Paystack,
                'Unable to process refund. Please try again.',
            );
        }
    }

    /**
     * Verify webhook signature using HMAC SHA512.
     */
    public function verifyWebhookSignature(string $payload, string $signature): bool
    {
        $webhookSecret = (string) config('paystack.webhook_secret');

        if ($webhookSecret === '') {
            Log::warning('Paystack webhook secret not configured');

            return false;
        }

        $expected = hash_hmac('sha512', $payload, $webhookSecret);

        return hash_equals($expected, $signature);
    }

    /**
     * Map network name to Paystack bank code for Ghana MoMo transfers.
     */
    private function paystackBankCode(string $network): string
    {
        return match ($network) {
            'mtn', 'momo_mtn' => 'MTN',
            'vodafone', 'momo_vodafone', 'telecel' => 'VOD',
            'airteltigo', 'momo_airteltigo', 'at' => 'ATL',
            default => 'MTN',
        };
    }
}
