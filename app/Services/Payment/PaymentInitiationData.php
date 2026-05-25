<?php

declare(strict_types=1);

namespace App\Services\Payment;

use App\Enums\PaymentMethod;

/**
 * DTO for payment initiation requests, gateway-agnostic.
 */
final readonly class PaymentInitiationData
{
    public function __construct(
        public string $reference,
        public int $amountInPesewas,
        public string $currency,
        public PaymentMethod $method,
        public string $callbackUrl,
        public ?string $email = null,
        public ?string $phone = null,
        public ?string $otp = null,
        public ?string $sessionId = null,
        public string $description = '',
        public array $metadata = [],
        /** Where Moolre's hosted POS redirects after the customer closes the page (success or cancel). Falls back to callbackUrl when null. */
        public ?string $redirectUrl = null,
    ) {}
}
