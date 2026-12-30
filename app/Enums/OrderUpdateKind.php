<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * What a team-only order update records. Status moves have no kind.
 */
enum OrderUpdateKind: string
{
    case CheckIn = 'check_in';
    case Approval = 'approval';
    case ChangeRequest = 'change_request';
}
