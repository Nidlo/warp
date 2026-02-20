<?php

declare(strict_types=1);

namespace App\Services\Sms;

use Illuminate\Support\Facades\Log;

class SmsService
{
    public function __construct(
        private readonly SmsGateway $primary,
        private readonly SmsGateway $failover,
    ) {}

    public function send(string $phone, string $message): bool
    {
        if ($this->primary->send($phone, $message)) {
            return true;
        }

        Log::warning('Primary SMS gateway failed, trying failover', [
            'phone' => substr($phone, 0, -4) . '****',
        ]);

        return $this->failover->send($phone, $message);
    }
}
