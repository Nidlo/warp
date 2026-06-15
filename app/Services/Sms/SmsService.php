<?php

declare(strict_types=1);

namespace App\Services\Sms;

use App\Enums\MessageChannel;
use App\Enums\MessageStatus;
use App\Models\OutboundMessage;
use App\Services\Messaging\OutboundMessageLogger;
use Illuminate\Support\Facades\Log;

class SmsService
{
    public function __construct(
        private readonly SmsGateway $primary,
        private readonly SmsGateway $failover,
        private readonly OutboundMessageLogger $logger,
    ) {}

    /**
     * Send an SMS and persist the outcome to the outbound-message log.
     *
     * @param  string|null  $category  Message category (e.g. `otp`, a notification type) for the log.
     * @param  string|null  $userId  Recipient user id when known (null for pre-auth OTPs).
     */
    public function send(string $phone, string $message, ?string $category = null, ?string $userId = null): bool
    {
        $result = $this->attempt($phone, $message);

        $this->logger->record(
            channel: MessageChannel::Sms,
            category: $category ?? 'general',
            recipient: $phone,
            body: $message,
            status: $result->success ? MessageStatus::Sent : MessageStatus::Failed,
            provider: $result->provider,
            senderId: $result->senderId,
            providerMessageId: $result->messageId,
            error: $result->error,
            userId: $userId,
            meta: ['trail' => $result->trail],
        );

        return $result->success;
    }

    /**
     * Re-send an existing logged message and fold the outcome back onto the
     * same row (attempts++). Used by the admin Retry action.
     */
    public function resend(OutboundMessage $message): bool
    {
        $result = $this->attempt($message->recipient, $message->body);

        $this->logger->markRetry(
            $message,
            $result->success ? MessageStatus::Sent : MessageStatus::Failed,
            $result->provider,
            $result->messageId,
            $result->error,
        );

        return $result->success;
    }

    /**
     * Try the primary gateway, then the failover. Returns the final
     * result with a per-gateway trail for the log; performs no logging
     * itself so both send() and resend() can reuse it.
     */
    private function attempt(string $phone, string $message): SmsSendResult
    {
        $primary = $this->primary->send($phone, $message);
        $trail = [$this->trailEntry($primary)];

        if ($primary->success) {
            return new SmsSendResult(
                success: true,
                provider: $primary->provider,
                senderId: $primary->senderId,
                messageId: $primary->messageId,
                trail: $trail,
            );
        }

        Log::warning('Primary SMS gateway failed, trying failover', [
            'phone' => substr($phone, 0, -4).'****',
        ]);

        $failover = $this->failover->send($phone, $message);
        $trail[] = $this->trailEntry($failover);

        return new SmsSendResult(
            success: $failover->success,
            provider: $failover->provider,
            senderId: $failover->senderId,
            messageId: $failover->messageId,
            error: $failover->success ? null : ($failover->error ?? $primary->error),
            trail: $trail,
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function trailEntry(SmsSendResult $result): array
    {
        return [
            'provider' => $result->provider,
            'success' => $result->success,
            'message_id' => $result->messageId,
            'error' => $result->error,
        ];
    }
}
