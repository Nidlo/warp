<?php

declare(strict_types=1);

namespace App\Enums;

enum ExternalPaymentStatus: string
{
    case Pending = 'pending';
    case Confirmed = 'confirmed';
    case Rejected = 'rejected';

    public function label(): string
    {
        return match ($this) {
            self::Pending => 'Pending Confirmation',
            self::Confirmed => 'Confirmed',
            self::Rejected => 'Rejected',
        };
    }
}
