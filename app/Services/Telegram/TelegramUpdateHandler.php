<?php

declare(strict_types=1);

namespace App\Services\Telegram;

/**
 * Acts on one verified, de-duplicated Telegram update.
 */
class TelegramUpdateHandler
{
    /** @param  array<string, mixed>  $update */
    public function handle(array $update): void {}
}
