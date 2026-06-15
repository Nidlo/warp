<?php

declare(strict_types=1);

namespace App\Services\Sms;

use App\Enums\MessageStatus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class MoolreSmsGateway implements SmsGateway
{
    private const PROVIDER = 'moolre';

    public function __construct(
        private readonly string $vaskey,
        private readonly string $senderId,
        private readonly string $baseUrl,
    ) {}

    public function send(string $phone, string $message): SmsSendResult
    {
        if ($this->vaskey === '' || $this->senderId === '') {
            Log::warning('Moolre SMS skipped (missing credentials)');

            return SmsSendResult::failure(self::PROVIDER, $this->senderId ?: null, 'Missing credentials');
        }

        $ref = (string) Str::uuid();

        try {
            $response = Http::withHeaders(['X-API-VASKEY' => $this->vaskey])
                ->post("{$this->baseUrl}/open/sms/send", [
                    'type' => 1,
                    'senderid' => $this->senderId,
                    'messages' => [
                        [
                            'recipient' => $phone,
                            'message' => $message,
                            'ref' => $ref,
                        ],
                    ],
                ]);

            // Moolre returns HTTP 200 with body { status: 1, code: "SMS01", ... }
            // on success; anything else (status: 0 + an ASMS* / ASMQ* error code)
            // is treated as failure so the failover gateway is tried next.
            if ($response->successful() && (int) $response->json('status') === 1) {
                Log::info('Moolre SMS sent', ['phone' => substr($phone, 0, -4).'****']);

                return new SmsSendResult(
                    success: true,
                    provider: self::PROVIDER,
                    senderId: $this->senderId,
                    messageId: $ref,
                );
            }

            Log::warning('Moolre SMS failed', [
                'status' => $response->status(),
                'code' => $response->json('code'),
                'message' => $response->json('message'),
            ]);

            return SmsSendResult::failure(
                self::PROVIDER,
                $this->senderId,
                (string) ($response->json('code') ?? 'HTTP '.$response->status()),
            );
        } catch (\Throwable $e) {
            Log::error('Moolre SMS exception', ['error' => $e->getMessage()]);

            return SmsSendResult::failure(self::PROVIDER, $this->senderId, $e->getMessage());
        }
    }

    public function checkStatus(string $providerMessageId): MessageStatus
    {
        return MessageStatus::Unknown;
    }
}
