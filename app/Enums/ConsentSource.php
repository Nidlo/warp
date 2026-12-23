<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Where a user gave or withdrew consent to be messaged.
 */
enum ConsentSource: string
{
    case Settings = 'settings';
    case Onboarding = 'onboarding';
    case Connect = 'connect';
    case Disconnect = 'disconnect';
    case TelegramStop = 'telegram_stop';
    case WhatsappStop = 'whatsapp_stop';
    case EmailUnsubscribe = 'email_unsubscribe';
}
