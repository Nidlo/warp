<?php

declare(strict_types=1);

namespace App\Services\Order;

use App\Enums\OrderStatus;
use App\Models\Order;
use App\Models\User;
use App\Services\Sms\SmsService;
use Illuminate\Support\Facades\Log;

class OrderNotificationService
{
    public function __construct(
        private readonly SmsService $sms,
    ) {}

    /**
     * Notify the client (via SMS) that their order has been created.
     */
    public function notifyOrderCreated(Order $order): void
    {
        if (! $this->shouldNotify($order)) {
            return;
        }

        $garmentType = $order->blueprint['garment_type'] ?? 'garment';
        $designerName = $order->designer?->full_name ?? 'your designer';

        $message = "StitchHub: Your order for {$garmentType} has been created by {$designerName}. You'll receive updates as it progresses.";

        $this->send($order, $message);
    }

    /**
     * Notify the client when the order reaches key milestones.
     */
    public function notifyStatusUpdate(Order $order, OrderStatus $newStatus): void
    {
        if (! $this->shouldNotify($order)) {
            return;
        }

        $message = match ($newStatus) {
            OrderStatus::FabricReady => 'StitchHub: Great news! The fabric for your order is ready. Production is starting soon.',
            OrderStatus::Ready => "StitchHub: Your order is ready for pickup! Contact your designer to arrange collection.",
            OrderStatus::Delivered => 'StitchHub: Your order has been delivered. Thank you for choosing StitchHub!',
            OrderStatus::Cancelled => 'StitchHub: Your order has been cancelled. Contact your designer for more details.',
            default => null,
        };

        if ($message !== null) {
            $this->send($order, $message);
        }
    }

    /**
     * Notify the other party when an order is edited.
     *
     * @param  string[]  $changes
     */
    public function notifyOrderEdited(Order $order, array $changes, User $editedBy): void
    {
        if (empty($changes)) {
            return;
        }

        $summary = implode(', ', array_slice($changes, 0, 3));
        if (count($changes) > 3) {
            $summary .= ' and more';
        }

        $isDesignerEdit = $order->designer_id === $editedBy->id;

        if ($isDesignerEdit && $this->shouldNotify($order)) {
            // Notify client
            $message = "StitchHub: Your order has been updated. Changes: {$summary}.";
            $this->send($order, $message);
        } elseif (! $isDesignerEdit) {
            // Notify designer
            $order->loadMissing('designer');
            $designerPhone = $order->designer?->phone;
            if ($designerPhone !== null && $designerPhone !== '') {
                $clientName = $order->client_name ?? $editedBy->full_name ?? 'your client';
                $message = "StitchHub: {$clientName} updated their order. Changes: {$summary}.";
                try {
                    $this->sms->send($designerPhone, $message);
                } catch (\Throwable $e) {
                    Log::warning('Failed to send order edit SMS to designer', [
                        'order_id' => $order->id,
                        'error' => $e->getMessage(),
                    ]);
                }
            }
        }
    }

    private function shouldNotify(Order $order): bool
    {
        return $order->client_phone !== null && $order->client_phone !== '';
    }

    private function send(Order $order, string $message): void
    {
        try {
            $this->sms->send($order->client_phone, $message);
        } catch (\Throwable $e) {
            Log::warning('Failed to send order SMS notification', [
                'order_id' => $order->id,
                'error' => $e->getMessage(),
            ]);
        }
    }
}
