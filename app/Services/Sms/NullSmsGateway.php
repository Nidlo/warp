<?php

declare(strict_types=1);

namespace App\Services\Sms;

/**
 * No-op SMS gateway. Slotted into the failover position when an admin
 * picks "None" so SmsService::send doesn't have to special-case a
 * missing failover. Always returns false so the caller can treat a
 * no-op the same as any other delivery failure.
 */
class NullSmsGateway implements SmsGateway
{
    public function send(string $phone, string $message): bool
    {
        return false;
    }
}
