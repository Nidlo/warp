<?php

declare(strict_types=1);

namespace App\Services\Notification;

use App\Enums\MessageChannel;
use App\Enums\MessageStatus;
use App\Models\OutboundMessage;
use App\Services\Mail\MailChannel;
use App\Services\Messaging\OutboundMessageLogger;
use Illuminate\Support\Facades\Log;
use Resend;
use Resend\Exceptions\ErrorException;
use Throwable;

/**
 * BE-NIDLO-NOTIF-08 - Thin wrapper over the Resend SDK. Sits below
 * NotificationService::send() so the channel router (push / sms /
 * email) stays one level of indirection thick. Every send is mirrored to
 * the outbound-message log so admin can inspect / retry it.
 *
 * Credentials + from-identity come from MailProviderSettings (DB override
 * first, .env fallback) so the key can be rotated from `/admin` without a
 * redeploy. No-op delivery when no key is configured (dev / CI) - the row
 * is still logged so the pipeline stays observable.
 *
 * NOT a Laravel Mailable. We deliberately bypass `Mail::to(...)->send`
 * because NotificationService already routes channels.
 */
class ResendMailer implements MailChannel
{
    public function __construct(
        private readonly MailProviderSettings $settings,
        private readonly OutboundMessageLogger $logger,
    ) {}

    public function isConfigured(): bool
    {
        return $this->settings->apiKey() !== '';
    }

    /**
     * Send a single transactional email and log it. Returns the Resend
     * message id on success, null on no-op or failure (callers don't
     * branch on the id; any failure is logged here).
     *
     * @param  string  $toAddress  Recipient.
     * @param  string  $subject  Subject line.
     * @param  string  $html  Fully-rendered HTML body.
     * @param  string|null  $unsubscribeUrl  Adds `List-Unsubscribe` header (RFC 8058).
     * @param  string|null  $category  Message category for the log (e.g. `otp`, a notification type).
     * @param  string|null  $userId  Recipient user id when known.
     */
    public function send(
        string $toAddress,
        string $subject,
        string $html,
        ?string $unsubscribeUrl = null,
        ?string $category = null,
        ?string $userId = null,
    ): ?string {
        $apiKey = $this->settings->apiKey();

        if ($apiKey === '') {
            // Dev-time path: no key configured. Log the row so the pipeline
            // is observable end-to-end, then bail. Production MUST set the key.
            Log::info('ResendMailer skipped: no Resend API key configured', [
                'email_hash' => substr(hash('sha256', $toAddress), 0, 8),
                'subject' => $subject,
            ]);

            $this->logger->record(
                channel: MessageChannel::Email,
                category: $category ?? 'general',
                recipient: $toAddress,
                body: $html,
                status: MessageStatus::Sent,
                provider: 'resend',
                subject: $subject,
                userId: $userId,
                meta: ['skipped' => 'no_api_key'],
            );

            return null;
        }

        $delivery = $this->deliver($apiKey, $toAddress, $subject, $html, $unsubscribeUrl);

        $this->logger->record(
            channel: MessageChannel::Email,
            category: $category ?? 'general',
            recipient: $toAddress,
            body: $html,
            status: $delivery['id'] !== null ? MessageStatus::Sent : MessageStatus::Failed,
            provider: 'resend',
            subject: $subject,
            providerMessageId: $delivery['id'],
            error: $delivery['error'],
            userId: $userId,
        );

        return $delivery['id'];
    }

    /**
     * Re-send an existing logged email row and fold the outcome back onto
     * the same row (attempts++). Used by the admin Retry action.
     */
    public function resend(OutboundMessage $message): bool
    {
        $apiKey = $this->settings->apiKey();
        if ($apiKey === '') {
            $this->logger->markRetry($message, MessageStatus::Failed, 'resend', null, 'No Resend API key configured');

            return false;
        }

        $delivery = $this->deliver($apiKey, $message->recipient, (string) $message->subject, $message->body);

        $this->logger->markRetry(
            $message,
            $delivery['id'] !== null ? MessageStatus::Sent : MessageStatus::Failed,
            'resend',
            $delivery['id'],
            $delivery['error'],
        );

        return $delivery['id'] !== null;
    }

    /**
     * Poll Resend for the last delivery event of a sent email. Best-effort:
     * any error or unknown shape returns Unknown rather than throwing.
     */
    public function checkStatus(string $providerMessageId): MessageStatus
    {
        $apiKey = $this->settings->apiKey();
        if ($apiKey === '') {
            return MessageStatus::Unknown;
        }

        try {
            $email = Resend::client($apiKey)->emails->get($providerMessageId);
            $event = is_object($email) ? ($email->last_event ?? null) : null;

            return match (is_string($event) ? mb_strtolower($event) : '') {
                'delivered' => MessageStatus::Delivered,
                'bounced', 'complained', 'failed' => MessageStatus::Undelivered,
                default => MessageStatus::Unknown,
            };
        } catch (Throwable $e) {
            Log::warning('Resend status check failed', ['exception' => $e->getMessage()]);

            return MessageStatus::Unknown;
        }
    }

    /**
     * Raw Resend call with no logging. Returns the message id (or null) and
     * a normalized error string so callers decide how to record it.
     *
     * @return array{id: ?string, error: ?string}
     */
    private function deliver(
        string $apiKey,
        string $toAddress,
        string $subject,
        string $html,
        ?string $unsubscribeUrl = null,
    ): array {
        $from = sprintf('%s <%s>', $this->settings->fromName(), $this->settings->fromAddress());

        $headers = [];
        if ($unsubscribeUrl !== null && $unsubscribeUrl !== '') {
            $headers['List-Unsubscribe'] = "<{$unsubscribeUrl}>";
            $headers['List-Unsubscribe-Post'] = 'List-Unsubscribe=One-Click';
        }

        try {
            $response = Resend::client($apiKey)->emails->send([
                'from' => $from,
                'to' => [$toAddress],
                'subject' => $subject,
                'html' => $html,
                'headers' => $headers,
            ]);

            if (! is_object($response)) {
                return ['id' => null, 'error' => 'Unexpected Resend response'];
            }

            /** @var mixed $id */
            $id = $response->id ?? null;

            return ['id' => is_string($id) || is_int($id) ? (string) $id : null, 'error' => null];
        } catch (ErrorException|Throwable $e) {
            // S-13 - log the technical detail, never let it bubble to a
            // user-facing surface. Email dispatch is fire-and-forget.
            Log::warning('ResendMailer send failed', [
                'email_hash' => substr(hash('sha256', $toAddress), 0, 8),
                'subject' => $subject,
                'exception' => $e->getMessage(),
            ]);

            return ['id' => null, 'error' => $e->getMessage()];
        }
    }
}
