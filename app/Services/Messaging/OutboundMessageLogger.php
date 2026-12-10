<?php

declare(strict_types=1);

namespace App\Services\Messaging;

use App\Enums\MessageChannel;
use App\Enums\MessageStatus;
use App\Models\OutboundMessage;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Single write path for the outbound-message log. Sits below SmsService /
 * ResendMailer so persistence stays in one place. Every write is
 * defensive: logging is telemetry, not the payload, so a log-table hiccup
 * must never roll back or throw out of the actual send path - it degrades
 * to a Log::warning and returns null.
 */
class OutboundMessageLogger
{
    /**
     * Categories whose body carries a one-time code. The log is readable by
     * support staff, so the code itself is never stored.
     */
    public const REDACTED_CATEGORIES = ['otp', 'admin_login_code'];

    public const REDACTED_BODY = '[one-time code withheld from the log]';

    /**
     * Persist one delivery attempt.
     *
     * @param  array<string, mixed>|null  $meta  Failover trail / provider extras.
     */
    public function record(
        MessageChannel $channel,
        string $category,
        string $recipient,
        string $body,
        MessageStatus $status,
        ?string $provider = null,
        ?string $senderId = null,
        ?string $subject = null,
        ?string $providerMessageId = null,
        ?string $error = null,
        ?string $userId = null,
        ?array $meta = null,
    ): ?OutboundMessage {
        try {
            return OutboundMessage::create([
                'channel' => $channel,
                'category' => $category !== '' ? $category : 'general',
                'provider' => $provider,
                'recipient' => $recipient,
                'sender_id' => $senderId,
                'subject' => $subject,
                'body' => in_array($category, self::REDACTED_CATEGORIES, true) ? self::REDACTED_BODY : $body,
                'status' => $status,
                'provider_message_id' => $providerMessageId,
                'error' => $error,
                'attempts' => 1,
                'user_id' => $userId,
                'meta' => $meta,
                'sent_at' => $status === MessageStatus::Failed ? null : now(),
                'last_attempt_at' => now(),
            ]);
        } catch (Throwable $e) {
            Log::warning('OutboundMessageLogger.record failed', [
                'channel' => $channel->value,
                'category' => $category,
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * Record a re-send on an existing row: bump attempts, refresh status /
     * provider / message id / error, and append the attempt to `meta`.
     */
    public function markRetry(
        OutboundMessage $message,
        MessageStatus $status,
        ?string $provider = null,
        ?string $providerMessageId = null,
        ?string $error = null,
    ): void {
        try {
            $history = ($message->meta ?? [])['retries'] ?? [];
            $history[] = [
                'at' => now()->toIso8601String(),
                'status' => $status->value,
                'provider' => $provider,
                'error' => $error,
            ];

            $message->forceFill([
                'status' => $status,
                'provider' => $provider ?? $message->provider,
                'provider_message_id' => $providerMessageId ?? $message->provider_message_id,
                'error' => $error,
                'attempts' => $message->attempts + 1,
                'meta' => array_merge($message->meta ?? [], ['retries' => $history]),
                'sent_at' => $status === MessageStatus::Failed ? $message->sent_at : now(),
                'last_attempt_at' => now(),
            ])->save();
        } catch (Throwable $e) {
            Log::warning('OutboundMessageLogger.markRetry failed', [
                'id' => $message->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    public function updateStatus(OutboundMessage $message, MessageStatus $status, ?string $error = null): void
    {
        try {
            $message->forceFill([
                'status' => $status,
                'error' => $error ?? $message->error,
            ])->save();
        } catch (Throwable $e) {
            Log::warning('OutboundMessageLogger.updateStatus failed', [
                'id' => $message->id,
                'error' => $e->getMessage(),
            ]);
        }
    }
}
