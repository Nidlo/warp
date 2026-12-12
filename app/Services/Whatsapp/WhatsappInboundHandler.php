<?php

declare(strict_types=1);

namespace App\Services\Whatsapp;

/**
 * Acts on one de-duplicated message a user sent to the Nidlo number.
 */
class WhatsappInboundHandler
{
    /** @param  array<string, mixed>  $message */
    public function handle(array $message): void {}
}
