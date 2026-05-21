<?php

declare(strict_types=1);

namespace App\Enums;

enum OrderStatus: string
{
    case Pending = 'pending';
    case Confirmed = 'confirmed';
    case FabricReady = 'fabric_ready';
    case Cutting = 'cutting';
    case Sewing = 'sewing';
    case Finishing = 'finishing';
    case Ready = 'ready';
    case Delivered = 'delivered';
    case Cancelled = 'cancelled';
    case Declined = 'declined';
    case Paused = 'paused';

    /**
     * Pause is only available before the first cut. Once cutting starts,
     * fabric is consumed against THIS order's measurements and the work
     * cannot be parked back into a draft without waste.
     */
    public function isPausable(): bool
    {
        return in_array($this, [self::Confirmed, self::FabricReady], true);
    }
}
