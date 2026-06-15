<?php

declare(strict_types=1);

namespace App\Services\Sms;

/**
 * Outcome of a single gateway send attempt. Carries the data the message
 * log and the later delivery-status check need: which provider handled
 * it, the sender ID actually used, the provider's own message id (when it
 * returns one) and a normalized error string on failure.
 */
final readonly class SmsSendResult
{
    /**
     * @param  array<int, array<string, mixed>>  $trail  Per-gateway attempt records (primary, then failover).
     */
    public function __construct(
        public bool $success,
        public string $provider,
        public ?string $senderId = null,
        public ?string $messageId = null,
        public ?string $error = null,
        public array $trail = [],
    ) {}

    public static function failure(string $provider, ?string $senderId = null, ?string $error = null): self
    {
        return new self(success: false, provider: $provider, senderId: $senderId, error: $error);
    }
}
