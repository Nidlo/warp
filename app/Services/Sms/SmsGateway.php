<?php

declare(strict_types=1);

namespace App\Services\Sms;

use App\Enums\MessageStatus;

interface SmsGateway
{
    /**
     * Send an SMS message, returning a result that carries the provider
     * name, sender ID used, provider message id (when returned) and the
     * error string on failure.
     */
    public function send(string $phone, string $message): SmsSendResult;

    /**
     * Poll the provider for the delivery status of a previously-sent
     * message. Providers without a delivery-report API return Unknown.
     */
    public function checkStatus(string $providerMessageId): MessageStatus;
}
