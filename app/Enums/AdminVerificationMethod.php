<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * QA-AD-AUTH-004 (rev) - Second-factor method an admin has enabled on
 * their account. The cascade order at login is:
 *
 *   Totp > Email > Sms > None
 *
 * If multiple are enabled the highest one wins by default, but the
 * admin can fall back to any other enabled method via a link on the
 * prompt screen (in case their authenticator is on a lost device).
 */
enum AdminVerificationMethod: string
{
    case Totp = 'totp';
    case Email = 'email';
    case Sms = 'sms';

    /**
     * Priority order (lower number = higher priority). Used to pick the
     * default method when multiple are enabled.
     */
    public function priority(): int
    {
        return match ($this) {
            self::Totp => 1,
            self::Email => 2,
            self::Sms => 3,
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::Totp => 'Authenticator app',
            self::Email => 'Email code',
            self::Sms => 'SMS code',
        };
    }
}
