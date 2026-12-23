<?php

declare(strict_types=1);

namespace App\Services\Messaging\PhoneVerification;

use App\Services\Sms\SmsService;

final class SmsDriver implements VerificationDriver
{
    public function __construct(private readonly SmsService $sms) {}

    public function key(): string
    {
        return 'sms';
    }

    public function isAvailable(): bool
    {
        return true;
    }

    public function send(string $e164, string $code): bool
    {
        return $this->sms->send($e164, "Your Nidlo verification code is: {$code}. It expires in 5 minutes.", 'otp');
    }
}
