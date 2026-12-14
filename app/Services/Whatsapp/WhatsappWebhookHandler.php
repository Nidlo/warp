<?php

declare(strict_types=1);

namespace App\Services\Whatsapp;

use App\Enums\DeliveryStatus;
use App\Models\DeliveryLog;
use Illuminate\Support\Facades\Cache;

/**
 * Applies one signed Cloud API webhook payload: delivery statuses move the
 * delivery log forward, and each inbound message is handled once.
 */
class WhatsappWebhookHandler
{
    private const DEDUPE_HOURS = 24;

    private const STATUSES = [
        'sent' => DeliveryStatus::Sent,
        'delivered' => DeliveryStatus::Delivered,
        'read' => DeliveryStatus::Read,
        'failed' => DeliveryStatus::Failed,
    ];

    public function __construct(private readonly WhatsappInboundHandler $inbound) {}

    /** @param  array<string, mixed>  $payload */
    public function handle(array $payload): void
    {
        foreach ((array) ($payload['entry'] ?? []) as $entry) {
            foreach ((array) ($entry['changes'] ?? []) as $change) {
                $value = (array) ($change['value'] ?? []);

                foreach ((array) ($value['statuses'] ?? []) as $status) {
                    $this->applyStatus((array) $status);
                }

                foreach ((array) ($value['messages'] ?? []) as $message) {
                    $this->receive((array) $message);
                }
            }
        }
    }

    /** @param  array<string, mixed>  $status */
    private function applyStatus(array $status): void
    {
        $next = self::STATUSES[$status['status'] ?? ''] ?? null;
        $id = $status['id'] ?? null;

        if ($next === null || ! is_string($id)) {
            return;
        }

        $log = DeliveryLog::query()
            ->where('channel', 'whatsapp')
            ->where('provider_message_id', $id)
            ->first();

        $code = $status['errors'][0]['code'] ?? null;

        $log?->advanceTo($next, is_int($code) ? "whatsapp_{$code}" : 'whatsapp_failed');
    }

    /** @param  array<string, mixed>  $message */
    private function receive(array $message): void
    {
        $id = $message['id'] ?? null;

        if (! is_string($id) || ! is_string($message['from'] ?? null)) {
            return;
        }

        if (Cache::add("whatsapp:message:{$id}", true, now()->addHours(self::DEDUPE_HOURS))) {
            $this->inbound->handle($message);
        }
    }
}
