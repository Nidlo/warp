<?php

declare(strict_types=1);

namespace App\Services\Telegram;

use RuntimeException;

/**
 * A Bot API call that did not succeed. Carries only the method and the HTTP
 * status (0 when Telegram could not be reached): the request URL holds the
 * bot token, so no lower-level message is kept.
 */
final class TelegramException extends RuntimeException
{
    public function __construct(public readonly string $method, public readonly int $status)
    {
        parent::__construct("Telegram {$method} failed with status {$status}.");
    }

    /** The user blocked the bot or deleted the chat. */
    public function isBlocked(): bool
    {
        return $this->status === 403;
    }
}
