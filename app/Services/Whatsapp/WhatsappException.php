<?php

declare(strict_types=1);

namespace App\Services\Whatsapp;

use RuntimeException;

/**
 * A Cloud API call that did not succeed. Carries the HTTP status (0 when
 * Meta could not be reached) and Meta's error code, never the request.
 */
final class WhatsappException extends RuntimeException
{
    public function __construct(
        public readonly string $method,
        public readonly int $status,
        public readonly ?int $metaCode = null,
    ) {
        parent::__construct("WhatsApp {$method} failed with status {$status}.");
    }
}
