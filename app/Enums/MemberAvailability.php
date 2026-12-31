<?php

declare(strict_types=1);

namespace App\Enums;

/** Whether an atelier member can take new work right now. */
enum MemberAvailability: string
{
    case Available = 'available';
    case Busy = 'busy';
    case Away = 'away';
}
