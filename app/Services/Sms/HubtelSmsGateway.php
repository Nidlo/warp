<?php

declare(strict_types=1);

namespace App\Services\Sms;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class HubtelSmsGateway implements SmsGateway
{
    public function __construct(
        private readonly string $clientId,
        private readonly string $clientSecret,
        private readonly string $senderId,
    ) {}

    public function send(string $phone, string $message): bool
    {
        try {
            $response = Http::withBasicAuth($this->clientId, $this->clientSecret)
                ->post('https://smsc.hubtel.com/v1/messages/send', [
                    'From' => $this->senderId,
                    'To' => $phone,
                    'Content' => $message,
                ]);

            if ($response->successful()) {
                Log::info('Hubtel SMS sent', ['phone' => substr($phone, 0, -4) . '****']);

                return true;
            }

            Log::warning('Hubtel SMS failed', [
                'status' => $response->status(),
                'body' => $response->body(),
            ]);

            return false;
        } catch (\Throwable $e) {
            Log::error('Hubtel SMS exception', ['error' => $e->getMessage()]);

            return false;
        }
    }
}
