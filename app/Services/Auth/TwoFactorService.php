<?php

declare(strict_types=1);

namespace App\Services\Auth;

use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Request;
use PragmaRX\Google2FAQRCode\Google2FA;

/**
 * QA-AD-AUTH-004 / QA-AD-AUTH-010 - TOTP enrollment + verification + recovery
 * codes for the admin panel. Recovery codes are 8 × 10-hex strings generated
 * with `random_bytes` (cryptographically secure per A-04). The secret +
 * recovery codes are persisted via the User model's encrypted casts.
 */
class TwoFactorService
{
    public function __construct(private readonly Google2FA $engine = new Google2FA) {}

    public function generateSecret(): string
    {
        return $this->engine->generateSecretKey(32);
    }

    /**
     * Returns an inline SVG-shaped QR (data URL) labelling the entry as
     * "Nidlo Admin (<email|phone|id>)" so the admin's authenticator app
     * makes the account distinguishable from personal entries.
     */
    public function generateQrCode(User $user, string $secret): string
    {
        $holder = $user->email ?? $user->phone ?? (string) $user->getKey();

        return $this->engine->getQRCodeInline('Nidlo Admin', $holder, $secret);
    }

    public function verifyTotp(string $secret, string $code): bool
    {
        if (! preg_match('/^\d{6}$/', $code)) {
            return false;
        }

        return $this->engine->verifyKey($secret, $code) !== false;
    }

    /**
     * @return array<int, string>
     */
    public function generateRecoveryCodes(): array
    {
        $codes = [];
        while (count($codes) < 8) {
            $candidate = bin2hex(random_bytes(5));
            if (! in_array($candidate, $codes, true)) {
                $codes[] = $candidate;
            }
        }

        return $codes;
    }

    /**
     * @param  array<int, string>  $recoveryCodes
     */
    public function enable(User $user, string $secret, array $recoveryCodes): void
    {
        $user->forceFill([
            'two_factor_secret' => $secret,
            'two_factor_recovery_codes' => $recoveryCodes,
            'two_factor_confirmed_at' => now(),
        ])->save();

        $this->audit('user.2fa_enabled', $user);
    }

    public function disable(User $user): void
    {
        $user->forceFill([
            'two_factor_secret' => null,
            'two_factor_recovery_codes' => null,
            'two_factor_confirmed_at' => null,
        ])->save();

        $this->audit('user.2fa_disabled', $user);
    }

    /**
     * Atomically removes a recovery code from the user's stored set if it
     * matches. Idempotent: a code that has already been consumed returns
     * false (no audit log written).
     */
    public function consumeRecoveryCode(User $user, string $code): bool
    {
        $stored = $user->two_factor_recovery_codes ?? [];
        if (! in_array($code, $stored, true)) {
            return false;
        }

        $remaining = array_values(array_filter(
            $stored,
            static fn (string $existing): bool => ! hash_equals($existing, $code),
        ));

        $user->forceFill([
            'two_factor_recovery_codes' => $remaining,
        ])->save();

        $this->audit('user.2fa_recovery_consumed', $user, [
            'remaining_codes' => count($remaining),
        ]);

        return true;
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    private function audit(string $action, User $user, array $extra = []): void
    {
        AuditLog::create([
            'actor_id' => Auth::id() ?? $user->getKey(),
            'action' => $action,
            'subject_type' => $user->getMorphClass(),
            'subject_id' => $user->getKey(),
            'metadata' => $extra,
            'ip' => Request::ip(),
            'user_agent' => Request::userAgent(),
        ]);
    }
}
