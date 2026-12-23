<?php

declare(strict_types=1);

namespace App\Enums;

enum DisputeStatus: string
{
    case Open = 'open';
    case Investigating = 'investigating';
    case Resolved = 'resolved';
    case Closed = 'closed';

    /**
     * Filament badge colour from the design-system status mapping.
     */
    public function color(): string
    {
        return match ($this) {
            self::Open => 'warning',
            self::Investigating => 'info',
            self::Resolved => 'success',
            self::Closed => 'gray',
        };
    }
}
