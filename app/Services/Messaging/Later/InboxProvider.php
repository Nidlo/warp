<?php

declare(strict_types=1);

namespace App\Services\Messaging\Later;

/**
 * Brings Messenger and Instagram direct messages into one inbox. Off until
 * `messaging.features.meta_inbox` is on.
 */
interface InboxProvider
{
    /**
     * Store one inbound message from a verified webhook payload.
     *
     * @param  array<string, mixed>  $payload
     */
    public function receive(array $payload): void;

    /**
     * Reply inside the 24-hour window. False when the window has closed.
     */
    public function reply(string $conversationId, string $text): bool;

    /**
     * Pass the conversation to a person, which allows replies for longer.
     */
    public function handToHuman(string $conversationId): void;
}
