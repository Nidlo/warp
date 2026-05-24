<?php

declare(strict_types=1);

namespace App\Services\Payment;

/**
 * Classifies gateway-transfer error responses as PERMANENT (no
 * automatic retry will succeed - escalate to admin) vs TRANSIENT
 * (network blip, gateway 5xx - keep retrying per backoff).
 *
 * Permanent errors are configuration/account-level problems that
 * require an admin to either fix the upstream (e.g. activate the
 * Moolre Transfer API, upgrade the Paystack business tier) or
 * refund the customer instead. Burning the full 10-try / 8-hour
 * retry budget on these is pure waste.
 */
final class PayoutErrorClassifier
{
    /**
     * Provider-specific codes / message substrings (lowercased) that
     * mean "no amount of retrying will help - admin must intervene".
     * Keys are illustrative; we match by value with str_contains.
     *
     * @var array<int, string>
     */
    private const PERMANENT_SIGNALS = [
        // Moolre: Transfer API not enabled on the account.
        'ain04',
        'api access not activated',

        // Paystack: starter accounts can't initiate transfers.
        'transfer_unavailable',
        'starter business',
        'starter merchants cannot',

        // Account-level disabled / merchant inactive (both gateways).
        'merchant inactive',
        'account not activated',
        'account is suspended',

        // Recipient validation rejections - retrying won't change the
        // recipient. Admin must contact the designer to fix the
        // wallet details.
        'invalid recipient',
        'invalid account number',
        'recipient not found',
    ];

    public static function isPermanent(GatewayResponse $response): bool
    {
        if ($response->success) {
            return false;
        }

        $haystack = strtolower($response->message);
        // Also fold the gateway's structured `code` field in - both
        // Moolre and Paystack put their error codes there.
        $code = $response->data['code'] ?? null;
        if (is_string($code)) {
            $haystack .= ' '.strtolower($code);
        }

        foreach (self::PERMANENT_SIGNALS as $signal) {
            if (str_contains($haystack, $signal)) {
                return true;
            }
        }

        return false;
    }
}
