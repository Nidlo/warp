<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Transport an outbound transactional message went out on. Push (FCM) is
 * intentionally absent - it is a schema-only feature and not logged yet.
 */
enum MessageChannel: string
{
    case Sms = 'sms';
    case Email = 'email';

    public function label(): string
    {
        return match ($this) {
            self::Sms => 'SMS',
            self::Email => 'Email',
        };
    }
}
