<?php

declare(strict_types=1);

namespace App\Services\Security;

use RuntimeException;

/**
 * Deterministic lookup hashes for encrypted PII columns.
 *
 * Phone numbers and email addresses are lookup keys (login, signup
 * dedupe, walk-in claim) so plain envelope encryption breaks them:
 * every encrypt produces a fresh nonce, so the same input hashes to
 * a different ciphertext, and WHERE phone = ? returns nothing.
 *
 * The fix is the standard hash-and-lookup pattern Signal / WhatsApp
 * use: store a deterministic HMAC alongside the encrypted column. The
 * HMAC is keyed by a pepper derived from the KEK so an attacker with
 * the database alone cannot rainbow-table the ~10^9 valid phone-number
 * space.
 *
 * Threat model:
 *   - DB leak alone: pepper unknown to attacker; brute-forcing phone
 *     hashes back to the plaintext is infeasible (requires HMAC eval
 *     of every candidate).
 *   - DB leak + APP_KEY leak: pepper recoverable, rainbow tables
 *     become practical. Same blast radius as the existing envelope
 *     encryption - this layer is for lookup support, not the primary
 *     defence.
 *   - Online enumeration: the unique-index lookup is constant-time
 *     per row; the attacker still needs to issue queries one at a
 *     time. Auth rate-limits gate that.
 */
final class PiiLookupService
{
    /**
     * Domain separators for the per-field peppers. Same KEK feeds
     * every pepper; salting by domain stops one column's hash from
     * matching another's even when the inputs collide.
     */
    private const PHONE_DOMAIN = 'pii-lookup-pepper:phone:v1';

    private const EMAIL_DOMAIN = 'pii-lookup-pepper:email:v1';

    public function __construct(
        private readonly KekProvider $kekProvider,
    ) {}

    /**
     * Hash a phone number for the users.phone_hash lookup column.
     * Input is normalised to E.164 (D-03) before hashing - operators
     * and clients should never pass the raw user input here.
     *
     * @return string 64-character lowercase hex (HMAC-SHA256). Stored
     *                as TEXT in Postgres for clean cross-driver
     *                parameter binding.
     */
    public function forPhone(string $e164): string
    {
        if ($e164 === '') {
            throw new RuntimeException('PiiLookup: phone must be a non-empty E.164 string');
        }
        if ($e164[0] !== '+') {
            // E.164 always starts with '+'. Catch a normalisation miss
            // BEFORE it produces a hash that never matches.
            throw new RuntimeException('PiiLookup: phone must be E.164 (starts with +), got "'.$e164.'"');
        }

        return hash_hmac('sha256', $e164, $this->pepperFor(self::PHONE_DOMAIN));
    }

    /**
     * Hash an email for users.email_hash. Caller normalises:
     * `mb_strtolower(trim($email))`.
     *
     * @return string 64-character lowercase hex
     */
    public function forEmail(string $normalised): string
    {
        if ($normalised === '') {
            throw new RuntimeException('PiiLookup: email must be a non-empty normalised string');
        }
        if ($normalised !== mb_strtolower($normalised)) {
            throw new RuntimeException('PiiLookup: email must be lowercased, got "'.$normalised.'"');
        }
        if ($normalised !== trim($normalised)) {
            throw new RuntimeException('PiiLookup: email must be trimmed, got "'.$normalised.'"');
        }

        return hash_hmac('sha256', $normalised, $this->pepperFor(self::EMAIL_DOMAIN));
    }

    private function pepperFor(string $domain): string
    {
        return hash('sha256', $this->kekProvider->key().$domain, true);
    }
}
