<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Telegram\TelegramClient;
use App\Services\Telegram\TelegramException;
use Illuminate\Console\Command;

/**
 * Points the Telegram bot at this environment's webhook, with the shared
 * secret Telegram must echo on every call.
 */
class TelegramSetWebhook extends Command
{
    protected $signature = 'telegram:set-webhook';

    protected $description = 'Register this environment\'s Telegram webhook URL and secret with the bot';

    public function handle(TelegramClient $telegram): int
    {
        $secret = (string) config('messaging.telegram.webhook_secret');

        if (! $telegram->isConfigured() || $secret === '') {
            $this->error('Set TELEGRAM_BOT_TOKEN and TELEGRAM_WEBHOOK_SECRET first.');

            return self::FAILURE;
        }

        $url = rtrim((string) config('app.url'), '/').'/api/webhooks/telegram';

        try {
            $telegram->setWebhook($url, $secret);
        } catch (TelegramException $e) {
            $this->error("Telegram refused the webhook (HTTP {$e->status}).");

            return self::FAILURE;
        }

        $this->info("Telegram webhook set to {$url}.");

        return self::SUCCESS;
    }
}
