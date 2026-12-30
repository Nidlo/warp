<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Who an order conversation is between: the designer and the client, or
 * the order's team without the client.
 */
enum ConversationKind: string
{
    case Client = 'client';
    case Team = 'team';
}
