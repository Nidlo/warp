<?php

declare(strict_types=1);

namespace App\Services\Telegram;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Thin Telegram Bot API client. The bot token is part of every request URL,
 * so nothing here logs a URL or a lower-level exception message.
 */
class TelegramClient
{
    private const BASE_URL = 'https://api.telegram.org';

    public function isConfigured(): bool
    {
        return filled(config('messaging.telegram.bot_token'));
    }

    /**
     * @param  array<string, mixed>|null  $replyMarkup
     * @return string The Telegram message id.
     */
    public function sendMessage(string $chatId, string $text, ?array $replyMarkup = null): string
    {
        $result = $this->call('sendMessage', array_filter([
            'chat_id' => $chatId,
            'text' => $text,
            'reply_markup' => $replyMarkup,
            'link_preview_options' => ['is_disabled' => true],
        ], fn ($value) => $value !== null));

        return (string) ($result['message_id'] ?? '');
    }

    public function setWebhook(string $url, string $secret): void
    {
        $this->call('setWebhook', [
            'url' => $url,
            'secret_token' => $secret,
            'allowed_updates' => ['message'],
            'drop_pending_updates' => false,
        ]);
    }

    /**
     * A one-time keyboard with a single button that shares the user's own
     * phone number.
     *
     * @return array<string, mixed>
     */
    public static function shareContactKeyboard(string $label): array
    {
        return [
            'keyboard' => [[['text' => $label, 'request_contact' => true]]],
            'one_time_keyboard' => true,
            'resize_keyboard' => true,
        ];
    }

    /**
     * One inline URL button per row.
     *
     * @param  array<int, array{0: string, 1: string}>  $buttons  label and URL pairs
     * @return array<string, mixed>
     */
    public static function linkButtons(array $buttons): array
    {
        return [
            'inline_keyboard' => array_map(
                fn (array $button) => [['text' => $button[0], 'url' => $button[1]]],
                $buttons,
            ),
        ];
    }

    /** @return array<string, mixed> */
    public static function removeKeyboard(): array
    {
        return ['remove_keyboard' => true];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function call(string $method, array $payload): array
    {
        $token = (string) config('messaging.telegram.bot_token');

        if ($token === '') {
            throw new TelegramException($method, 0);
        }

        try {
            $response = Http::timeout(10)
                ->retry(2, 250, fn ($exception) => $exception instanceof ConnectionException, throw: false)
                ->asJson()
                ->post(self::BASE_URL."/bot{$token}/{$method}", $payload);
        } catch (ConnectionException) {
            Log::warning('Telegram API unreachable', ['method' => $method]);

            throw new TelegramException($method, 0);
        }

        if (! $response->successful() || $response->json('ok') !== true) {
            Log::warning('Telegram API call failed', ['method' => $method, 'status' => $response->status()]);

            throw new TelegramException($method, $response->status());
        }

        return (array) $response->json('result', []);
    }
}
