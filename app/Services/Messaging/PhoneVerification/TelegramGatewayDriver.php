<?php

declare(strict_types=1);

namespace App\Services\Messaging\PhoneVerification;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/** Sends the code as a Telegram message to the number, through the Telegram Gateway API. */
final class TelegramGatewayDriver implements VerificationDriver
{
    private const URL = 'https://gatewayapi.telegram.org/sendVerificationMessage';

    public function key(): string
    {
        return 'telegram_gateway';
    }

    public function isAvailable(): bool
    {
        return filled(config('messaging.telegram.gateway_token'));
    }

    public function send(string $e164, string $code): bool
    {
        try {
            $response = Http::withToken((string) config('messaging.telegram.gateway_token'))
                ->timeout(10)
                ->asJson()
                ->post(self::URL, ['phone_number' => $e164, 'code' => $code]);
        } catch (ConnectionException) {
            Log::warning('telegram gateway unreachable');

            return false;
        }

        if ($response->json('ok') === true) {
            return true;
        }

        Log::warning('telegram gateway refused', ['status' => $response->status()]);

        return false;
    }
}
