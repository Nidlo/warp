<?php

declare(strict_types=1);

namespace App\Services\Messaging\Channels;

use App\Models\User;

/**
 * One way of reaching a user outside the notification feed. Implementations
 * never throw: a failed send comes back as a failed DeliveryResult.
 */
interface MessagingChannel
{
    /** The channel key used in preferences, consents and delivery logs. */
    public function key(): string;

    /** Whether this user can be reached here right now. */
    public function isAvailableFor(User $user): bool;

    public function send(User $user, OutboundMessage $message): DeliveryResult;
}
