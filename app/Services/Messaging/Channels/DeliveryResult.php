<?php

declare(strict_types=1);

namespace App\Services\Messaging\Channels;

/**
 * The outcome of one send. Costs are integer micro-USD.
 */
final readonly class DeliveryResult
{
    public function __construct(
        public bool $ok,
        public ?string $providerMessageId = null,
        public ?string $errorCode = null,
        public int $costMinor = 0,
    ) {}

    public static function sent(?string $providerMessageId = null, int $costMinor = 0): self
    {
        return new self(true, $providerMessageId, null, $costMinor);
    }

    public static function failed(string $errorCode): self
    {
        return new self(false, null, $errorCode);
    }
}
