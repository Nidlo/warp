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
}
