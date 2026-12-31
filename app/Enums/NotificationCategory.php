<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * The kinds of message a user chooses apps for. Preferences are stored
 * per category and channel: {category: {channel: bool}}.
 */
enum NotificationCategory: string
{
    case Orders = 'orders';
    case Payments = 'payments';
    case Messages = 'messages';
    case Reminders = 'reminders';
    case Team = 'team';
    case Marketing = 'marketing';

    /** Channel keys a user can switch per category. */
    public const CHANNELS = ['in_app', 'push', 'email', 'sms', 'telegram', 'whatsapp'];

    /** Channel keys that are chat apps (see ContactChannelType). */
    public const CHAT_CHANNELS = ['telegram', 'whatsapp'];

    /**
     * Channels on by default, before the user changes anything. The
     * primary chat app is added for orders and payments in
     * User::wantsChannel; marketing is off everywhere until opted in.
     *
     * @return list<string>
     */
    public function defaultChannels(): array
    {
        return match ($this) {
            self::Orders => ['in_app', 'push', 'email'],
            self::Payments => ['in_app', 'push', 'email', 'sms'],
            self::Messages => ['in_app', 'push'],
            self::Reminders => ['in_app', 'push', 'email'],
            self::Team => ['in_app', 'push', 'email'],
            self::Marketing => [],
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::Orders => 'Orders',
            self::Payments => 'Payments',
            self::Messages => 'Messages',
            self::Reminders => 'Reminders',
            self::Team => 'Team',
            self::Marketing => 'News and offers',
        };
    }
}
