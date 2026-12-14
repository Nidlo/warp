<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Chat apps a user can connect to receive messages from Nidlo.
 */
enum ContactChannelType: string
{
    case Telegram = 'telegram';
    case Whatsapp = 'whatsapp';
    case Messenger = 'messenger';
    case Instagram = 'instagram';

    public function label(): string
    {
        return match ($this) {
            self::Telegram => 'Telegram',
            self::Whatsapp => 'WhatsApp',
            self::Messenger => 'Messenger',
            self::Instagram => 'Instagram',
        };
    }
}
