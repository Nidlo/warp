<?php

declare(strict_types=1);

namespace App\GraphQL\Mutations;

use App\Models\User;
use App\Services\Telegram\TelegramLinkService;
use Carbon\CarbonInterface;
use GraphQL\Error\Error;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;

final class StartTelegramLink
{
    private const PER_HOUR = 5;

    public function __construct(private readonly TelegramLinkService $links) {}

    /**
     * A one-time t.me link that connects the caller's Telegram chat.
     *
     * @return array{url: string, expiresAt: CarbonInterface}
     */
    public function __invoke(mixed $root, array $args): array
    {
        /** @var User $user */
        $user = Auth::user();

        if (blank(config('messaging.telegram.bot_username'))) {
            throw new Error('Telegram is not available right now. Please try again later.');
        }

        $key = 'telegram-link:'.$user->id;

        if (RateLimiter::tooManyAttempts($key, self::PER_HOUR)) {
            throw new Error('Too many attempts. Please try again in an hour.');
        }
        RateLimiter::hit($key, 3600);

        return $this->links->start($user);
    }
}
