<?php

declare(strict_types=1);

namespace App\Services\Sms;

interface SmsGateway
{
    /**
     * Send an SMS message.
     *
     * @return bool Whether the SMS was sent successfully.
     */
    public function send(string $phone, string $message): bool;
}
