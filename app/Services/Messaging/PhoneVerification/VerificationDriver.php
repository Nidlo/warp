<?php

declare(strict_types=1);

namespace App\Services\Messaging\PhoneVerification;

/** One paid way to deliver a phone verification code. */
interface VerificationDriver
{
    public function key(): string;

    public function isAvailable(): bool;

    public function send(string $e164, string $code): bool;
}
