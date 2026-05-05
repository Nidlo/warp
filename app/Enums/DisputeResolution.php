<?php

declare(strict_types=1);

namespace App\Enums;

enum DisputeResolution: string
{
    case Refund = 'refund';
    case PartialRefund = 'partial_refund';
    case NoAction = 'no_action';
    case FavorDesigner = 'favor_designer';
    case FavorClient = 'favor_client';

    public function triggersRefund(): bool
    {
        return match ($this) {
            self::Refund, self::PartialRefund => true,
            default => false,
        };
    }
}
