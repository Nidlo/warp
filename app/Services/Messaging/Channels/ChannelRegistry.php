<?php

declare(strict_types=1);

namespace App\Services\Messaging\Channels;

/**
 * Every channel driver, by key.
 */
final class ChannelRegistry
{
    /** @var array<string, MessagingChannel> */
    private array $channels = [];

    public function __construct(
        InAppChannel $inApp,
        PushChannel $push,
        EmailChannel $email,
        SmsChannel $sms,
        TelegramChannel $telegram,
        WhatsappChannel $whatsapp,
    ) {
        foreach ([$inApp, $push, $email, $sms, $telegram, $whatsapp] as $channel) {
            $this->channels[$channel->key()] = $channel;
        }
    }

    public function get(string $key): ?MessagingChannel
    {
        return $this->channels[$key] ?? null;
    }

    /** @return array<string, MessagingChannel> */
    public function all(): array
    {
        return $this->channels;
    }
}
