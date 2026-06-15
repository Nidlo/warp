<?php

declare(strict_types=1);

namespace App\Services\Sms;

use App\Enums\MessageStatus;

/**
 * No-op SMS gateway. Slotted into the failover position when an admin
 * picks "None" so SmsService doesn't have to special-case a missing
 * failover. Always reports failure so the caller treats a no-op the same
 * as any other delivery failure.
 */
class NullSmsGateway implements SmsGateway
{
    public function send(string $phone, string $message): SmsSendResult
    {
        return SmsSendResult::failure('none', null, 'No failover gateway configured');
    }

    public function checkStatus(string $providerMessageId): MessageStatus
    {
        return MessageStatus::Unknown;
    }
}
