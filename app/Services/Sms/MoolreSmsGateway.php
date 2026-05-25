<?php

declare(strict_types=1);

namespace App\Services\Sms;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class MoolreSmsGateway implements SmsGateway
{
    public function __construct(
        private readonly string $vaskey,
        private readonly string $senderId,
        private readonly string $baseUrl,
    ) {}

    public function send(string $phone, string $message): bool
    {
        if ($this->vaskey === '' || $this->senderId === '') {
            Log::warning('Moolre SMS skipped (missing credentials)');

            return false;
        }

        try {
            $response = Http::withHeaders(['X-API-VASKEY' => $this->vaskey])
                ->post("{$this->baseUrl}/open/sms/send", [
                    'type' => 1,
                    'senderid' => $this->senderId,
                    'messages' => [
                        [
                            'recipient' => $phone,
                            'message' => $message,
                            'ref' => (string) Str::uuid(),
                        ],
                    ],
                ]);

            // Moolre returns HTTP 200 with body { status: 1, code: "SMS01", ... }
            // on success; anything else (status: 0 + an ASMS* / ASMQ* error code)
            // is treated as failure so the failover gateway is tried next.
            if ($response->successful() && (int) $response->json('status') === 1) {
                Log::info('Moolre SMS sent', ['phone' => substr($phone, 0, -4).'****']);

                return true;
            }

            Log::warning('Moolre SMS failed', [
                'status' => $response->status(),
                'code' => $response->json('code'),
                'message' => $response->json('message'),
            ]);

            return false;
        } catch (\Throwable $e) {
            Log::error('Moolre SMS exception', ['error' => $e->getMessage()]);

            return false;
        }
    }
}
