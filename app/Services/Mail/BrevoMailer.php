<?php

declare(strict_types=1);

namespace App\Services\Mail;

use App\Enums\MessageChannel;
use App\Enums\MessageStatus;
use App\Services\Messaging\OutboundMessageLogger;
use App\Services\Notification\MailProviderSettings;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Sends transactional email through Brevo's SMTP API. The sender identity
 * is shared with Resend (MailProviderSettings); the key comes from
 * services.brevo.key.
 */
class BrevoMailer implements MailChannel
{
    private const ENDPOINT = 'https://api.brevo.com/v3/smtp/email';

    public function __construct(
        private readonly MailProviderSettings $settings,
        private readonly OutboundMessageLogger $logger,
    ) {}

    public function isConfigured(): bool
    {
        return $this->apiKey() !== '';
    }

    public function send(
        string $toAddress,
        string $subject,
        string $html,
        ?string $unsubscribeUrl = null,
        ?string $category = null,
        ?string $userId = null,
    ): ?string {
        if (! $this->isConfigured()) {
            $this->log(MessageStatus::Sent, $toAddress, $subject, $html, $category, $userId, null, null, ['skipped' => 'no_api_key']);

            return null;
        }

        $payload = [
            'sender' => ['name' => $this->settings->fromName(), 'email' => $this->settings->fromAddress()],
            'to' => [['email' => $toAddress]],
            'subject' => $subject,
            'htmlContent' => $html,
        ];

        if ($unsubscribeUrl !== null && $unsubscribeUrl !== '') {
            $payload['headers'] = [
                'List-Unsubscribe' => "<{$unsubscribeUrl}>",
                'List-Unsubscribe-Post' => 'List-Unsubscribe=One-Click',
            ];
        }

        $id = null;
        $error = null;

        try {
            $response = Http::withHeaders(['api-key' => $this->apiKey()])
                ->acceptJson()
                ->timeout(10)
                ->retry(2, 500, throw: false)
                ->post(self::ENDPOINT, $payload);

            $messageId = $response->json('messageId');
            if ($response->successful() && is_string($messageId) && $messageId !== '') {
                $id = $messageId;
            } else {
                $error = 'Brevo returned HTTP '.$response->status();
            }
        } catch (Throwable $e) {
            $error = $e->getMessage();
        }

        if ($error !== null) {
            Log::warning('BrevoMailer send failed', [
                'email_hash' => substr(hash('sha256', $toAddress), 0, 8),
                'error' => $error,
            ]);
        }

        $this->log($id !== null ? MessageStatus::Sent : MessageStatus::Failed, $toAddress, $subject, $html, $category, $userId, $id, $error);

        return $id;
    }

    private function apiKey(): string
    {
        return (string) config('services.brevo.key', '');
    }

    /**
     * @param  array<string, string>|null  $meta
     */
    private function log(
        MessageStatus $status,
        string $toAddress,
        string $subject,
        string $html,
        ?string $category,
        ?string $userId,
        ?string $providerMessageId,
        ?string $error,
        ?array $meta = null,
    ): void {
        $this->logger->record(
            channel: MessageChannel::Email,
            category: $category ?? 'general',
            recipient: $toAddress,
            body: $html,
            status: $status,
            provider: 'brevo',
            subject: $subject,
            providerMessageId: $providerMessageId,
            error: $error,
            userId: $userId,
            meta: $meta,
        );
    }
}
