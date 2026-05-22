<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Lifecycle of a designer-issued payment link.
 *
 * `active` is the only state the receiving page accepts. `used` means
 * the link was successfully paid (transitions on payment success).
 * `revoked` is a designer-initiated cancel of an unpaid link.
 *
 * Note: no `expired` state in Slice 2 - expiry timers ship later if
 * the beta surfaces a need.
 */
enum PaymentLinkStatus: string
{
    case Active = 'active';
    case Used = 'used';
    case Revoked = 'revoked';

    public function label(): string
    {
        return match ($this) {
            self::Active => 'Active',
            self::Used => 'Paid',
            self::Revoked => 'Revoked',
        };
    }
}
