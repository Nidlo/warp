<?php

declare(strict_types=1);

namespace App\Enums;

enum PaymentStatus: string
{
    case Pending = 'pending';
    case Success = 'success';
    case Failed = 'failed';
    case Refunded = 'refunded';

    /**
     * Filament badge colour from the design-system status mapping.
     */
    public function color(): string
    {
        return match ($this) {
            self::Pending => 'info',
            self::Success => 'success',
            self::Failed => 'danger',
            self::Refunded => 'warning',
        };
    }
}
