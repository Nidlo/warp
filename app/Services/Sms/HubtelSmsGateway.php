<?php

declare(strict_types=1);

namespace App\Services\Sms;

use App\Enums\MessageStatus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class HubtelSmsGateway implements SmsGateway
{
    private const PROVIDER = 'hubtel';

    public function __construct(
        private readonly string $clientId,
        private readonly string $clientSecret,
        private readonly string $senderId,
    ) {}

    public function send(string $phone, string $message): SmsSendResult
    {
        try {
            $response = Http::withBasicAuth($this->clientId, $this->clientSecret)
                ->post('https://smsc.hubtel.com/v1/messages/send', [
                    'From' => $this->senderId,
                    'To' => $phone,
                    'Content' => $message,
                ]);

            if ($response->successful()) {
                Log::info('Hubtel SMS sent', ['phone' => substr($phone, 0, -4).'****']);

                $id = $response->json('MessageId') ?? $response->json('data.MessageId');

                return new SmsSendResult(
                    success: true,
                    provider: self::PROVIDER,
                    senderId: $this->senderId,
                    messageId: is_scalar($id) ? (string) $id : null,
                );
            }

            Log::warning('Hubtel SMS failed', [
                'status' => $response->status(),
                'body' => $response->body(),
            ]);

            return SmsSendResult::failure(self::PROVIDER, $this->senderId, 'HTTP '.$response->status());
        } catch (\Throwable $e) {
            Log::error('Hubtel SMS exception', ['error' => $e->getMessage()]);

            return SmsSendResult::failure(self::PROVIDER, $this->senderId, $e->getMessage());
        }
    }

    public function checkStatus(string $providerMessageId): MessageStatus
    {
        // Hubtel exposes delivery state via callback registration rather than a
        // simple polling endpoint, so there is nothing reliable to poll here.
        return MessageStatus::Unknown;
    }
}
