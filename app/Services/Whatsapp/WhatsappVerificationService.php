<?php

declare(strict_types=1);

namespace App\Services\Whatsapp;

use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Cache;

/**
 * One-time codes the user sends to the Nidlo WhatsApp number to prove they
 * own the phone they write from. Eight base32 characters, so guessing one
 * within its ten minutes is impractical; only a hash is stored.
 */
class WhatsappVerificationService
{
    public const TTL_SECONDS = 600;

    private const ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

    private const LENGTH = 8;

    /** @return array{url: string, expiresAt: CarbonInterface} */
    public function start(User $user): array
    {
        $code = '';
        for ($i = 0; $i < self::LENGTH; $i++) {
            $code .= self::ALPHABET[random_int(0, strlen(self::ALPHABET) - 1)];
        }

        Cache::put(self::key($code), $user->id, self::TTL_SECONDS);

        $number = preg_replace('/\D/', '', (string) config('messaging.whatsapp.business_number'));

        return [
            'url' => "https://wa.me/{$number}?text=VERIFY%20{$code}",
            'expiresAt' => now()->addSeconds(self::TTL_SECONDS),
        ];
    }

    public function consume(string $code): ?User
    {
        $userId = Cache::pull(self::key(strtoupper($code)));

        return is_string($userId) ? User::query()->find($userId) : null;
    }

    private static function key(string $code): string
    {
        return 'whatsapp:verify:'.hash('sha256', $code);
    }
}
