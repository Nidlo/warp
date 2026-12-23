<?php

declare(strict_types=1);

namespace App\Services\Messaging\Channels;

use App\Enums\ContactChannelType;
use App\Models\ContactChannel;
use App\Models\User;
use App\Services\Telegram\TelegramClient;
use App\Services\Telegram\TelegramException;

/**
 * Sends through the Nidlo bot to the user's linked Telegram chat. A user who
 * blocked the bot has the chat marked stopped, so it is not tried again.
 */
final class TelegramChannel implements MessagingChannel
{
    public function __construct(private readonly TelegramClient $telegram) {}

    public function key(): string
    {
        return 'telegram';
    }

    public function isAvailableFor(User $user): bool
    {
        return $this->telegram->isConfigured() && $this->chatOf($user) !== null;
    }

    public function send(User $user, OutboundMessage $message): DeliveryResult
    {
        $chat = $this->chatOf($user);

        if ($chat === null) {
            return DeliveryResult::failed('telegram_unavailable');
        }

        $link = $message->linkFor($this->key());

        try {
            $messageId = $this->telegram->sendMessage(
                $chat->identifier,
                $message->title."\n".$message->body,
                $link === null ? null : TelegramClient::linkButtons([['Open', $link]]),
            );
        } catch (TelegramException $e) {
            if ($e->isBlocked()) {
                $chat->forceFill(['stopped_at' => now()])->save();

                return DeliveryResult::failed('telegram_blocked');
            }

            return DeliveryResult::failed('telegram_failed');
        }

        return DeliveryResult::sent($messageId);
    }

    private function chatOf(User $user): ?ContactChannel
    {
        return $user->contactChannels()
            ->active()
            ->where('channel', ContactChannelType::Telegram)
            ->first();
    }
}
