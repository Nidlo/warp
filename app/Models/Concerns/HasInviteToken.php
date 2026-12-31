<?php

declare(strict_types=1);

namespace App\Models\Concerns;

/**
 * An invite whose plain token lives only in its link; the row keeps the
 * SHA-256 hash and the used, revoked and expiry times.
 */
trait HasInviteToken
{
    public static function hashToken(string $token): string
    {
        return hash('sha256', $token);
    }

    /** pending, used, revoked or expired. */
    public function status(): string
    {
        return match (true) {
            $this->used_at !== null => 'used',
            $this->revoked_at !== null => 'revoked',
            $this->expires_at->isPast() => 'expired',
            default => 'pending',
        };
    }
}
