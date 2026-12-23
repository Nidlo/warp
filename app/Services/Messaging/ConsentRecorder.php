<?php

declare(strict_types=1);

namespace App\Services\Messaging;

use App\Enums\ConsentSource;
use App\Enums\ContactChannelType;
use App\Enums\NotificationCategory;
use App\Models\NotificationConsent;
use App\Models\User;
use InvalidArgumentException;

/**
 * Writes the consent history every opt-in and opt-out must leave behind.
 */
final class ConsentRecorder
{
    /**
     * @param  NotificationCategory|null  $category  null covers every category
     */
    public function record(
        User $user,
        ?NotificationCategory $category,
        string $channel,
        bool $granted,
        ConsentSource $source,
    ): NotificationConsent {
        $known = [...NotificationCategory::CHANNELS, ...array_column(ContactChannelType::cases(), 'value')];

        if (! in_array($channel, $known, true)) {
            throw new InvalidArgumentException("Unknown channel [{$channel}].");
        }

        return NotificationConsent::create([
            'user_id' => $user->getKey(),
            'category' => $category,
            'channel' => $channel,
            'granted' => $granted,
            'source' => $source,
        ]);
    }
}
