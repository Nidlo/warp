<?php

declare(strict_types=1);

namespace App\Services\Payment;

use App\Enums\PaymentProvider;

final readonly class GatewayResponse
{
    /**
     * @param  array<string, mixed>  $data  Raw provider response data
     */
    public function __construct(
        public bool $success,
        public string $message,
        public PaymentProvider $provider,
        public ?string $authorizationUrl = null,
        public ?string $providerReference = null,
        public ?string $providerStatus = null,
        public bool $requiresOtp = false,
        public ?string $sessionId = null,
        public array $data = [],
        public bool $outcomeUnknown = false,
    ) {}

    public static function failed(PaymentProvider $provider, string $message, array $data = []): self
    {
        return new self(
            success: false,
            message: $message,
            provider: $provider,
            data: $data,
        );
    }

    /**
     * The gateway may or may not have acted on the request (timeout, dropped
     * connection, 5xx, or "duplicate reference"). For a transfer this means
     * the money may already have left: it must be reconciled, never retried.
     */
    public static function unknown(PaymentProvider $provider, string $message, array $data = []): self
    {
        return new self(
            success: false,
            message: $message,
            provider: $provider,
            data: $data,
            outcomeUnknown: true,
        );
    }
}
