<?php

declare(strict_types=1);

namespace App\Services\Payment;

use App\Enums\PaymentProvider;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class MoolreService implements PaymentGateway
{
    public function __construct(
        private readonly string $apiUser,
        private readonly string $publicKey,
        private readonly string $secretKey,
        private readonly string $accountNumber,
        private readonly string $baseUrl,
        private readonly array $channels,
    ) {}

    public function provider(): PaymentProvider
    {
        return PaymentProvider::Moolre;
    }

    /**
     * Initialize a payment.
     *
     * For MoMo: sends USSD prompt directly via /open/transact/payment.
     * For Card: generates a payment link via /embed/link.
     *
     * Handles OTP flow: if TP14, returns requiresOtp=true with sessionId.
     * When called again with OTP+sessionId, verifies and initiates payment.
     */
    public function initializePayment(PaymentInitiationData $data): GatewayResponse
    {
        if ($data->method->isMomo()) {
            return $this->initiateMomoPayment($data);
        }

        return $this->generatePaymentLink($data);
    }

    /**
     * Check payment status via POST /open/transact/status.
     */
    public function checkStatus(string $reference): GatewayResponse
    {
        try {
            $response = Http::withHeaders($this->publicHeaders())
                ->timeout(15)
                ->post("{$this->baseUrl}/open/transact/status", [
                    'type' => 1,
                    'idtype' => 'externalref',
                    'id' => $reference,
                    'accountnumber' => $this->accountNumber,
                ]);

            $body = $response->json();

            if (! $response->successful() || ($body['status'] ?? 0) !== 1) {
                return GatewayResponse::failed(
                    PaymentProvider::Moolre,
                    $body['message'] ?? 'Status check failed',
                    $body ?? [],
                );
            }

            $txData = $body['data'] ?? [];
            $txStatus = (int) ($txData['txstatus'] ?? -1);

            $providerStatus = match ($txStatus) {
                1 => 'success',
                0 => 'pending',
                2 => 'failed',
                default => 'unknown',
            };

            return new GatewayResponse(
                success: true,
                message: $body['message'] ?? 'Status retrieved',
                provider: PaymentProvider::Moolre,
                providerReference: $txData['transactionid'] ?? null,
                providerStatus: $providerStatus,
                data: $txData,
            );
        } catch (\Throwable $e) {
            Log::error('Moolre checkStatus exception', [
                'reference' => $reference,
                'error' => $e->getMessage(),
            ]);

            return GatewayResponse::failed(
                PaymentProvider::Moolre,
                'Unable to check payment status.',
            );
        }
    }

    /**
     * Moolre does not have a dedicated refund API endpoint.
     * Refunds are handled manually or via the dashboard.
     */
    public function initiateRefund(string $reference, ?int $amountInPesewas = null): GatewayResponse
    {
        Log::info('Moolre refund requested (manual process)', [
            'reference' => $reference,
            'amount_pesewas' => $amountInPesewas,
        ]);

        return GatewayResponse::failed(
            PaymentProvider::Moolre,
            'Moolre refunds must be processed manually via the dashboard.',
        );
    }

    /**
     * Verify webhook by comparing the secret field.
     * For Moolre, $signature is the `secret` field from the webhook payload.
     */
    public function verifyWebhook(string $payload, string $signature): bool
    {
        $webhookSecret = (string) config('moolre.webhook_secret');

        if ($webhookSecret === '') {
            Log::warning('Moolre webhook secret not configured');

            return false;
        }

        return hash_equals($webhookSecret, $signature);
    }

    public function supportsMethod(string $method): bool
    {
        return in_array($method, ['card', 'momo_mtn', 'momo_vodafone', 'momo_airteltigo'], true);
    }

    /**
     * Transfer funds to a MoMo recipient via POST /open/transact/transfer.
     * Uses secret key (X-API-KEY) instead of public key.
     * Network codes for transfers: 1=MTN, 5=AT, 6=Telecel.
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
            $amountGhs = $this->pesewasToGhs($amountInPesewas);
            $networkCode = $this->transferNetworkCode($network);

            $payload = [
                'type' => 1,
                'channel' => $networkCode,
                'currency' => 'GHS',
                'amount' => $amountGhs,
                'recipient' => $this->formatPhone($phone),
                'externalref' => $reference,
                'accountnumber' => $this->accountNumber,
                'reference' => $description ?: 'StitchHub Payout',
                'recipientname' => $name,
            ];

            $response = Http::withHeaders($this->secretHeaders())
                ->timeout(30)
                ->post("{$this->baseUrl}/open/transact/transfer", $payload);

            $body = $response->json();
            $code = $body['code'] ?? '';

            // Success — transfer initiated
            if ($response->successful() && ($body['status'] ?? 0) === 1) {
                return new GatewayResponse(
                    success: true,
                    message: $body['message'] ?? 'Transfer initiated.',
                    provider: PaymentProvider::Moolre,
                    providerReference: is_string($body['data'] ?? null) ? $body['data'] : null,
                    providerStatus: 'pending',
                    data: $body,
                );
            }

            // Duplicate reference
            if ($code === 'TP13') {
                return GatewayResponse::failed(
                    PaymentProvider::Moolre,
                    'Duplicate transfer reference.',
                    $body,
                );
            }

            Log::warning('Moolre initiateTransfer failed', [
                'reference' => $reference,
                'code' => $code,
                'response' => $body,
            ]);

            return GatewayResponse::failed(
                PaymentProvider::Moolre,
                $body['message'] ?? 'Transfer initiation failed.',
                $body ?? [],
            );
        } catch (\Throwable $e) {
            Log::error('Moolre initiateTransfer exception', [
                'reference' => $reference,
                'error' => $e->getMessage(),
            ]);

            return GatewayResponse::failed(
                PaymentProvider::Moolre,
                'Transfer service unavailable. Please try again.',
            );
        }
    }

    // ── Private Methods ─────────────────────────────────────────

    /**
     * Direct MoMo payment via POST /open/transact/payment.
     * Handles OTP flow (TP14 → OTP required, TP17 → OTP verified).
     */
    private function initiateMomoPayment(PaymentInitiationData $data): GatewayResponse
    {
        try {
            $channel = $this->channels[$data->method->value] ?? '13';
            $amountGhs = $this->pesewasToGhs($data->amountInPesewas);

            $payload = [
                'type' => 1,
                'channel' => $channel,
                'currency' => $data->currency,
                'amount' => $amountGhs,
                'payer' => $this->formatPhone($data->phone ?? ''),
                'externalref' => $data->reference,
                'accountnumber' => $this->accountNumber,
                'reference' => $data->description ?: 'StitchHub Payment',
                'sessionid' => $data->sessionId ?? '',
                'otpcode' => $data->otp ?? '',
            ];

            $response = Http::withHeaders($this->publicHeaders())
                ->timeout(30)
                ->post("{$this->baseUrl}/open/transact/payment", $payload);

            $body = $response->json();
            $code = $body['code'] ?? '';

            // OTP required (first-time payer)
            if ($code === 'TP14') {
                return new GatewayResponse(
                    success: true,
                    message: 'OTP verification required. Check your phone.',
                    provider: PaymentProvider::Moolre,
                    requiresOtp: true,
                    sessionId: $body['data'] ?? null,
                    data: $body,
                );
            }

            // OTP verified — Moolre internally proceeds to send USSD prompt
            if ($code === 'TP17') {
                return new GatewayResponse(
                    success: true,
                    message: 'OTP verified. Payment prompt sent to phone.',
                    provider: PaymentProvider::Moolre,
                    providerReference: is_string($body['data'] ?? null) ? $body['data'] : null,
                    providerStatus: 'pending',
                    data: $body,
                );
            }

            // Payment prompt sent successfully (pending approval)
            if ($code === 'TR099') {
                return new GatewayResponse(
                    success: true,
                    message: 'Payment prompt sent. Approve on your phone.',
                    provider: PaymentProvider::Moolre,
                    providerReference: is_string($body['data'] ?? null) ? $body['data'] : null,
                    providerStatus: 'pending',
                    data: $body,
                );
            }

            // Duplicate external reference
            if ($code === 'TP13') {
                return GatewayResponse::failed(
                    PaymentProvider::Moolre,
                    'Duplicate payment reference. Please try again.',
                    $body,
                );
            }

            // Invalid OTP
            if ($code === 'TP15') {
                return GatewayResponse::failed(
                    PaymentProvider::Moolre,
                    'Invalid OTP code. Please try again.',
                    $body,
                );
            }

            // Any other non-success response
            if (! $response->successful() || ($body['status'] ?? 0) !== 1) {
                Log::warning('Moolre initiateMomoPayment failed', [
                    'reference' => $data->reference,
                    'code' => $code,
                    'response' => $body,
                ]);

                return GatewayResponse::failed(
                    PaymentProvider::Moolre,
                    $body['message'] ?? 'Payment initiation failed.',
                    $body ?? [],
                );
            }

            // Generic success
            return new GatewayResponse(
                success: true,
                message: $body['message'] ?? 'Payment initiated.',
                provider: PaymentProvider::Moolre,
                providerReference: is_string($body['data'] ?? null) ? $body['data'] : null,
                providerStatus: 'pending',
                data: $body,
            );
        } catch (\Throwable $e) {
            Log::error('Moolre initiateMomoPayment exception', [
                'reference' => $data->reference,
                'error' => $e->getMessage(),
            ]);

            return GatewayResponse::failed(
                PaymentProvider::Moolre,
                'Payment service unavailable. Please try again.',
            );
        }
    }

    /**
     * Generate a hosted payment link via POST /embed/link.
     * Used for card payments and as a universal fallback.
     */
    private function generatePaymentLink(PaymentInitiationData $data): GatewayResponse
    {
        try {
            $amountGhs = $this->pesewasToGhs($data->amountInPesewas);

            $payload = [
                'type' => 1,
                'amount' => (string) $amountGhs,
                'email' => $data->email ?? '',
                'externalref' => $data->reference,
                'callback' => $data->callbackUrl,
                'redirect' => $data->callbackUrl,
                'reusable' => '0',
                'currency' => $data->currency,
                'accountnumber' => $this->accountNumber,
                'metadata' => $data->metadata,
            ];

            $response = Http::withHeaders($this->publicHeaders())
                ->timeout(30)
                ->post("{$this->baseUrl}/embed/link", $payload);

            $body = $response->json();

            if (! $response->successful() || ($body['status'] ?? 0) !== 1) {
                Log::warning('Moolre generatePaymentLink failed', [
                    'reference' => $data->reference,
                    'response' => $body,
                ]);

                return GatewayResponse::failed(
                    PaymentProvider::Moolre,
                    $body['message'] ?? 'Failed to generate payment link.',
                    $body ?? [],
                );
            }

            $linkData = $body['data'] ?? [];

            return new GatewayResponse(
                success: true,
                message: 'Payment link generated.',
                provider: PaymentProvider::Moolre,
                authorizationUrl: $linkData['authorization_url'] ?? null,
                providerReference: $linkData['reference'] ?? null,
                providerStatus: 'pending',
                data: $body,
            );
        } catch (\Throwable $e) {
            Log::error('Moolre generatePaymentLink exception', [
                'reference' => $data->reference,
                'error' => $e->getMessage(),
            ]);

            return GatewayResponse::failed(
                PaymentProvider::Moolre,
                'Payment service unavailable. Please try again.',
            );
        }
    }

    /**
     * Convert pesewas (integer) to GHS (float with 2 decimal places).
     * Moolre expects amounts in GHS, e.g., 150.00.
     */
    private function pesewasToGhs(int $pesewas): float
    {
        return round($pesewas / 100, 2);
    }

    /**
     * Ensure phone is in 233XXXXXXXXX format (no leading +).
     */
    private function formatPhone(string $phone): string
    {
        $phone = preg_replace('/[^0-9]/', '', $phone) ?? '';

        if (str_starts_with($phone, '0') && strlen($phone) === 10) {
            return '233' . substr($phone, 1);
        }

        if (str_starts_with($phone, '+233')) {
            return substr($phone, 1);
        }

        return $phone;
    }

    /**
     * Map network name to Moolre transfer network code.
     * Transfer codes differ from payment channel codes.
     */
    private function transferNetworkCode(string $network): string
    {
        return match ($network) {
            'mtn', 'momo_mtn' => '1',
            'airteltigo', 'momo_airteltigo', 'at' => '5',
            'vodafone', 'momo_vodafone', 'telecel' => '6',
            default => '1', // default to MTN
        };
    }

    /**
     * @return array<string, string>
     */
    private function publicHeaders(): array
    {
        return [
            'X-API-USER' => $this->apiUser,
            'X-API-PUBKEY' => $this->publicKey,
            'Content-Type' => 'application/json',
        ];
    }

    /**
     * Headers for sensitive operations (transfers) using secret key.
     *
     * @return array<string, string>
     */
    private function secretHeaders(): array
    {
        return [
            'X-API-USER' => $this->apiUser,
            'X-API-KEY' => $this->secretKey,
            'Content-Type' => 'application/json',
        ];
    }
}
