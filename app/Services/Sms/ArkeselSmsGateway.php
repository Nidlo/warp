<?php

declare(strict_types=1);

namespace App\Services\Sms;

use App\Enums\MessageStatus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class ArkeselSmsGateway implements SmsGateway
{
    private const PROVIDER = 'arkesel';

    public function __construct(
        private readonly string $apiKey,
        private readonly string $senderId,
    ) {}

    public function send(string $phone, string $message): SmsSendResult
    {
        try {
            $response = Http::withHeaders(['api-key' => $this->apiKey])
                ->post('https://sms.arkesel.com/api/v2/sms/send', [
                    'sender' => $this->senderId,
                    'recipients' => [$phone],
                    'message' => $message,
                ]);

            if ($response->successful()) {
                Log::info('Arkesel SMS sent', ['phone' => substr($phone, 0, -4).'****']);

                return new SmsSendResult(
                    success: true,
                    provider: self::PROVIDER,
                    senderId: $this->senderId,
                    messageId: $this->extractMessageId($response->json()),
                );
            }

            Log::warning('Arkesel SMS failed', [
                'status' => $response->status(),
                'body' => $response->body(),
            ]);

            return SmsSendResult::failure(
                provider: self::PROVIDER,
                senderId: $this->senderId,
                error: 'HTTP '.$response->status(),
            );
        } catch (\Throwable $e) {
            Log::error('Arkesel SMS exception', ['error' => $e->getMessage()]);

            return SmsSendResult::failure(self::PROVIDER, $this->senderId, $e->getMessage());
        }
    }

    public function checkStatus(string $providerMessageId): MessageStatus
    {
        try {
            // TODO(snad): confirm the v2 delivery-report path + response shape
            // against the current Arkesel docs before relying on this in prod.
            $response = Http::withHeaders(['api-key' => $this->apiKey])
                ->get("https://sms.arkesel.com/api/v2/sms/{$providerMessageId}");

            if (! $response->successful()) {
                return MessageStatus::Unknown;
            }

            return $this->mapStatus((string) ($response->json('data.status') ?? $response->json('status') ?? ''));
        } catch (\Throwable $e) {
            Log::warning('Arkesel status check failed', ['error' => $e->getMessage()]);

            return MessageStatus::Unknown;
        }
    }

    /**
     * @param  array<string, mixed>|null  $json
     */
    private function extractMessageId(?array $json): ?string
    {
        if ($json === null) {
            return null;
        }

        $id = $json['data'][0]['id'] ?? $json['data']['id'] ?? $json['id'] ?? null;

        return is_string($id) || is_int($id) ? (string) $id : null;
    }

    private function mapStatus(string $raw): MessageStatus
    {
        return match (mb_strtolower($raw)) {
            'delivered', 'delivrd' => MessageStatus::Delivered,
            'failed', 'undelivered', 'undeliv', 'rejected', 'expired' => MessageStatus::Undelivered,
            default => MessageStatus::Unknown,
        };
    }
}
