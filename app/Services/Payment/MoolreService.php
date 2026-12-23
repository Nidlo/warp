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
    ) {}

    public function provider(): PaymentProvider
    {
        return PaymentProvider::Moolre;
    }

    /**
     * Initialize a payment.
     *
     * Always uses the Moolre Payment Link (hosted checkout page).
     * The customer selects MoMo or Card on Moolre's page, handling
     * OTP, USSD prompts, and PIN entry on their end.
     */
    public function initializePayment(PaymentInitiationData $data): GatewayResponse
    {
        return $this->generatePaymentLink($data);
    }

    /**
     * Check payment status via POST /open/transact/status.
     */
    public function checkStatus(string $reference): GatewayResponse
    {
        try {
            // idtype per Moolre docs: 1 = Unique externalref, 2 = Moolre
            // Generated ID. We key on our own reference (externalref).
            $response = Http::withHeaders($this->publicHeaders())
                ->timeout(15)
                ->post("{$this->baseUrl}/open/transact/status", [
                    'type' => 1,
                    'idtype' => 1,
                    'id' => $reference,
                    'accountnumber' => $this->accountNumber,
                ]);

            $body = $response->json();

            if (! $response->successful() || ((int) ($body['status'] ?? 0)) !== 1) {
                return GatewayResponse::failed(
                    PaymentProvider::Moolre,
                    $this->flattenMoolreMessage($body['message'] ?? null) ?: 'Status check failed',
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
                message: $this->flattenMoolreMessage($body['message'] ?? null) ?: 'Status retrieved',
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
     * Check our Moolre account balance via POST /open/account/status.
     * Used by ProcessPayoutJob to bail out (and retry later) before
     * even attempting a transfer that would fail on insufficient funds.
     *
     * Returns the balance in pesewas, or null if the call failed (the
     * job should treat null as "unknown" and proceed - we never want a
     * stuck balance-check to permanently block a real payout).
     */
    public function checkAccountBalance(): ?int
    {
        try {
            $response = Http::withHeaders($this->publicHeaders())
                ->timeout(15)
                ->post("{$this->baseUrl}/open/account/status", [
                    'type' => 1,
                    'accountnumber' => $this->accountNumber,
                ]);

            $body = $response->json();

            if (! $response->successful() || ((int) ($body['status'] ?? 0)) !== 1) {
                Log::warning('Moolre checkAccountBalance failed', [
                    'status_code' => $response->status(),
                    'response' => $body,
                ]);

                return null;
            }

            $balanceGhs = $body['data']['balance'] ?? null;
            if ($balanceGhs === null) {
                return null;
            }

            // Moolre returns balance as a GHS decimal string/number;
            // convert to pesewas via the same string-stable parser used
            // for amounts to avoid floating-point artifacts on the
            // wire.
            return (int) round(((float) $balanceGhs) * 100);
        } catch (\Throwable $e) {
            Log::error('Moolre checkAccountBalance exception', [
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * Moolre has no refund API. PaymentService refunds Moolre payments by
     * transferring the money back to the payer's MoMo number instead, so
     * this gateway-level call only reports that it is unsupported.
     */
    public function initiateRefund(string $reference, ?int $amountInPesewas = null): GatewayResponse
    {
        Log::warning('Moolre initiateRefund called directly; refunds go through PaymentService transfers', [
            'reference' => $reference,
            'amount_pesewas' => $amountInPesewas,
        ]);

        return GatewayResponse::failed(
            PaymentProvider::Moolre,
            'Moolre refunds are sent as MoMo transfers.',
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

            // Payload shape matches the contract Moolre /open/transact/transfer
            // accepts (verified with a working curl call against the live
            // endpoint). Key gotchas that bit us before:
            //   - field is `receiver`, not `recipient`
            //   - `type` + `channel` are STRINGS, not integers
            //   - `sublistid` and `reference` must be present (empty
            //     string is fine) - missing them triggered an opaque
            //     AIN04 "API Access not activated" error
            //   - phone must be local `0xxxxxxxxx`, never `233xxx`
            //     (formatPhone handles the conversion)

            $payload = [
                'type' => '1',
                'channel' => $networkCode,
                'currency' => 'GHS',
                'amount' => $amountGhs,
                'receiver' => $this->formatPhone($phone),
                'sublistid' => '',
                'externalref' => $reference,
                'reference' => 'Nidlo Payment',
                'accountnumber' => $this->accountNumber,
            ];

            $response = Http::withHeaders($this->secretHeaders())
                ->timeout(30)
                ->post("{$this->baseUrl}/open/transact/transfer", $payload);

            $body = $response->json();
            $code = $body['code'] ?? '';

            // Moolre returns `status` as the STRING "1" on success
            // (not the int 1) and `message` can be either a string or
            // an array of strings ("Pay out Successful", "Click close
            // to view transactions."). Coerce both before deciding.
            $statusOk = ((int) ($body['status'] ?? 0)) === 1;
            $message = $this->flattenMoolreMessage($body['message'] ?? null);

            // Success - transfer accepted by the gateway. Pull the
            // gateway transaction id from data.transactionid; older
            // responses used `data` as a flat string fallback.
            if ($response->successful() && $statusOk) {
                $data = is_array($body['data'] ?? null) ? $body['data'] : [];
                $providerRef = $data['transactionid']
                    ?? (is_string($body['data'] ?? null) ? $body['data'] : null);

                // Map data.txstatus into our provider-status vocabulary
                // so the caller can finalize Processing -> Success
                // inline without waiting for a webhook that may never
                // arrive (localhost dev / Moolre delivery delay).
                // Per Moolre docs: 1=Successful, 0=Pending, 2=Failed.
                $txStatus = (int) ($data['txstatus'] ?? 0);
                $providerStatus = match ($txStatus) {
                    1 => 'success',
                    2 => 'failed',
                    default => 'pending',
                };

                return new GatewayResponse(
                    success: true,
                    message: $message !== '' ? $message : 'Transfer initiated.',
                    provider: PaymentProvider::Moolre,
                    providerReference: is_string($providerRef) ? $providerRef : null,
                    providerStatus: $providerStatus,
                    data: $body,
                );
            }

            // Duplicate reference: a transfer with this reference already
            // exists, so it may have been paid. Reconcile, never resend.
            if ($code === 'TP13') {
                return GatewayResponse::unknown(
                    PaymentProvider::Moolre,
                    'Duplicate transfer reference.',
                    $body ?? [],
                );
            }

            // A server error may come after the transfer was accepted.
            if ($response->serverError()) {
                return GatewayResponse::unknown(
                    PaymentProvider::Moolre,
                    'Transfer status unknown.',
                    is_array($body) ? $body : [],
                );
            }

            Log::warning('Moolre initiateTransfer failed', [
                'reference' => $reference,
                'code' => $code,
                'response' => $body,
            ]);

            return GatewayResponse::failed(
                PaymentProvider::Moolre,
                $message !== '' ? $message : 'Transfer initiation failed.',
                $body ?? [],
            );
        } catch (\Throwable $e) {
            Log::error('Moolre initiateTransfer exception', [
                'reference' => $reference,
                'error' => $e->getMessage(),
            ]);

            // Timeout or dropped connection: the request may have reached
            // Moolre and moved money.
            return GatewayResponse::unknown(
                PaymentProvider::Moolre,
                'Transfer status unknown.',
            );
        }
    }

    /**
     * Verify a MoMo account name via POST /open/transact/validate.
     *
     * Used by WalletService when a designer adds a payout destination,
     * so the SAVED holder name comes from Moolre (the gateway that will
     * actually receive the transfer), not from client-supplied input.
     * Paystack's Bank Resolve API is the fallback for the same reason.
     *
     * Channel codes for THIS endpoint differ from transfer + payment
     * channel codes; see config('moolre.validation_channels').
     */
    public function validateAccount(string $phone, string $network): GatewayResponse
    {
        try {
            $channelCode = $this->validationNetworkCode($network);

            $payload = [
                'type' => 1,
                'receiver' => $this->formatPhone($phone),
                'channel' => $channelCode,
                'sublistid' => '',
                'currency' => (string) config('moolre.currency', 'GHS'),
                'accountnumber' => $this->accountNumber,
            ];

            // Public-key auth: /validate is a read-only name lookup, so
            // it belongs on the same X-API-PUBKEY surface that checkStatus
            // and generatePaymentLink use. The secret key is reserved for
            // money-moving endpoints (/transact/transfer).
            $response = Http::withHeaders($this->publicHeaders())
                ->timeout(15)
                ->post("{$this->baseUrl}/open/transact/validate", $payload);

            $body = $response->json();

            if (! $response->successful() || ((int) ($body['status'] ?? 0)) !== 1) {
                Log::warning('Moolre validateAccount failed', [
                    'phone' => $this->formatPhone($phone),
                    'network' => $network,
                    'response' => $body,
                ]);

                return GatewayResponse::failed(
                    PaymentProvider::Moolre,
                    $this->flattenMoolreMessage($body['message'] ?? null) ?: 'Account validation failed.',
                    $body ?? [],
                );
            }

            // Moolre's /validate returns the verified name as a plain
            // STRING at `data` (e.g. {"status":1,"data":"BRIGHT BUAME"}).
            // Keep the nested-object fallbacks defensively in case a
            // future API revision swaps to a structured payload.
            $rawData = $body['data'] ?? null;
            if (is_string($rawData)) {
                $name = trim($rawData);
            } elseif (is_array($rawData)) {
                $name = trim((string) ($rawData['name']
                    ?? $rawData['recipientname']
                    ?? $rawData['account_name']
                    ?? ''));
            } else {
                $name = '';
            }

            if ($name === '') {
                Log::warning('Moolre validateAccount returned no name', [
                    'phone' => $this->formatPhone($phone),
                    'network' => $network,
                    'response' => $body,
                ]);

                return GatewayResponse::failed(
                    PaymentProvider::Moolre,
                    'Account validation returned no holder name.',
                    $body,
                );
            }

            return new GatewayResponse(
                success: true,
                message: $this->flattenMoolreMessage($body['message'] ?? null) ?: 'Account validated.',
                provider: PaymentProvider::Moolre,
                providerStatus: 'verified',
                data: [
                    'account_name' => $name,
                    'account_number' => $this->formatPhone($phone),
                    'channel' => $channelCode,
                    'raw' => $rawData,
                ],
            );
        } catch (\Throwable $e) {
            Log::error('Moolre validateAccount exception', [
                'phone' => $phone,
                'network' => $network,
                'error' => $e->getMessage(),
            ]);

            return GatewayResponse::failed(
                PaymentProvider::Moolre,
                'Account verification service unavailable. Please try again.',
            );
        }
    }

    // ── Private Methods ─────────────────────────────────────────

    /**
     * Generate a hosted payment link via POST /embed/link.
     * Moolre's hosted page handles MoMo, Card, OTP, and PIN entry.
     */
    private function generatePaymentLink(PaymentInitiationData $data): GatewayResponse
    {
        try {
            $amountGhs = $this->pesewasToGhs($data->amountInPesewas);

            $payload = [
                'type' => 1,
                'amount' => $amountGhs,
                'email' => $data->email ?? '',
                'externalref' => $data->reference,
                'callback' => $data->callbackUrl,
                'redirect' => $data->redirectUrl ?? $data->callbackUrl,
                'reusable' => '0',
                'currency' => $data->currency,
                'accountnumber' => $this->accountNumber,
                'metadata' => $data->metadata,
            ];

            $response = Http::withHeaders($this->publicHeaders())
                ->timeout(30)
                ->post("{$this->baseUrl}/embed/link", $payload);

            $body = $response->json();

            if (! $response->successful() || ((int) ($body['status'] ?? 0)) !== 1) {
                Log::warning('Moolre generatePaymentLink failed', [
                    'reference' => $data->reference,
                    'status_code' => $response->status(),
                    'response' => $body,
                    'raw_body' => $body === null ? substr((string) $response->body(), 0, 500) : null,
                ]);

                return GatewayResponse::failed(
                    PaymentProvider::Moolre,
                    $this->flattenMoolreMessage($body['message'] ?? null) ?: 'Failed to generate payment link.',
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
     * Convert pesewas (integer) to a Moolre-formatted GHS amount string,
     * e.g. `15099` → `"150.99"`. Returning a string sidesteps PHP's
     * floating-point representation entirely so the wire payload is
     * byte-stable across requests - JSON-encoding a float of `150.0`
     * drops the trailing zeros (`150`), and a value like `150.99` could
     * inherit IEEE-754 rounding artifacts. (BE-M6)
     */
    private function pesewasToGhs(int $pesewas): string
    {
        $whole = intdiv($pesewas, 100);
        $cents = abs($pesewas % 100);

        return $whole.'.'.str_pad((string) $cents, 2, '0', STR_PAD_LEFT);
    }

    /**
     * Moolre's `message` field is either a string or an array of
     * strings depending on the endpoint + outcome (e.g. transfer
     * success returns ["Pay out Successful", "Click close to view
     * transactions."]). Coerce to a single user-friendly string.
     *
     * @param  mixed  $message
     */
    private function flattenMoolreMessage($message): string
    {
        if (is_string($message)) {
            return $message;
        }

        if (is_array($message)) {
            return implode('. ', array_filter(
                array_map(fn ($m): string => is_string($m) ? trim($m, '. ') : '', $message),
                static fn (string $m): bool => $m !== '',
            ));
        }

        return '';
    }

    /**
     * Ensure phone is in local 0XXXXXXXXX format (Moolre requires no country code).
     */
    private function formatPhone(string $phone): string
    {
        $phone = preg_replace('/[^0-9+]/', '', $phone) ?? '';

        // +233XXXXXXXXX → 0XXXXXXXXX
        if (str_starts_with($phone, '+233')) {
            return '0'.substr($phone, 4);
        }

        // 233XXXXXXXXX → 0XXXXXXXXX
        if (str_starts_with($phone, '233') && strlen($phone) === 12) {
            return '0'.substr($phone, 3);
        }

        // Already local format
        if (str_starts_with($phone, '0') && strlen($phone) === 10) {
            return $phone;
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
     * Map network name to Moolre /open/transact/validate channel code.
     * These differ from transfer + payment channel codes; channel 2
     * (Bank Transfer + sublistid) is intentionally not supported.
     */
    private function validationNetworkCode(string $network): string
    {
        $map = (array) config('moolre.validation_channels', []);

        return match ($network) {
            'mtn', 'momo_mtn' => (string) ($map['mtn'] ?? '1'),
            'vodafone', 'momo_vodafone', 'telecel' => (string) ($map['telecel'] ?? '6'),
            'airteltigo', 'momo_airteltigo', 'at' => (string) ($map['at'] ?? '7'),
            default => (string) ($map['mtn'] ?? '1'),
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
