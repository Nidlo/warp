<?php

declare(strict_types=1);

namespace App\Services\Sms;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class ArkeselSmsGateway implements SmsGateway
{
    public function __construct(
        private readonly string $apiKey,
        private readonly string $senderId,
    ) {}

    public function send(string $phone, string $message): bool
    {
        try {
            $response = Http::withHeaders(['api-key' => $this->apiKey])
                ->post('https://sms.arkesel.com/api/v2/sms/send', [
                    'sender' => $this->senderId,
                    'recipients' => [$phone],
                    'message' => $message,
                ]);

            if ($response->successful()) {
                Log::info('Arkesel SMS sent', ['phone' => substr($phone, 0, -4) . '****']);

                return true;
            }

            Log::warning('Arkesel SMS failed', [
                'status' => $response->status(),
                'body' => $response->body(),
            ]);

            return false;
        } catch (\Throwable $e) {
            Log::error('Arkesel SMS exception', ['error' => $e->getMessage()]);

            return false;
        }
    }
}
