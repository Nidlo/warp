<?php

declare(strict_types=1);

namespace App\Services\Messaging\Channels;

use App\Models\User;

/**
 * The notification feed. The row is written before any channel runs, so
 * this channel only reports that it landed.
 */
final class InAppChannel implements MessagingChannel
{
    public function key(): string
    {
        return 'in_app';
    }

    public function isAvailableFor(User $user): bool
    {
        return true;
    }

    public function send(User $user, OutboundMessage $message): DeliveryResult
    {
        return DeliveryResult::sent();
    }
}
