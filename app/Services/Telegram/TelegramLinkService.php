<?php

declare(strict_types=1);

namespace App\Services\Telegram;

use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Cache;

/**
 * One-time links that tie a Telegram chat to the signed-in user. Only a hash
 * of the token is stored; a token works once and expires after ten minutes.
 */
class TelegramLinkService
{
    public const TTL_SECONDS = 600;

    /** @return array{url: string, expiresAt: CarbonInterface} */
    public function start(User $user): array
    {
        $token = bin2hex(random_bytes(16));
        Cache::put(self::key($token), $user->id, self::TTL_SECONDS);

        $bot = ltrim((string) config('messaging.telegram.bot_username'), '@');

        return [
            'url' => "https://t.me/{$bot}?start={$token}",
            'expiresAt' => now()->addSeconds(self::TTL_SECONDS),
        ];
    }

    public function consume(string $token): ?User
    {
        if (preg_match('/^[a-f0-9]{32}$/', $token) !== 1) {
            return null;
        }

        $userId = Cache::pull(self::key($token));

        return is_string($userId) ? User::query()->find($userId) : null;
    }

    private static function key(string $token): string
    {
        return 'telegram:link:'.hash('sha256', $token);
    }
}
