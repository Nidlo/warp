<?php

declare(strict_types=1);

namespace App\Services\Order;

use App\Enums\NotificationType;
use App\Enums\OrderStatus;
use App\Models\Order;
use App\Models\User;
use App\Services\Notification\NotificationService;
use App\Services\Sms\SmsService;
use Illuminate\Support\Facades\Log;

class OrderNotificationService
{
    public function __construct(
        private readonly SmsService $sms,
        private readonly NotificationService $notifications,
    ) {}

    /**
     * Notify the client (via SMS) that their order has been created.
     * Also creates an in-app notification for the designer.
     */
    public function notifyOrderCreated(Order $order): void
    {
        $garmentType = $order->blueprint['garment_type'] ?? 'garment';
        $designerName = $order->designer?->full_name ?? 'your designer';

        // SMS to client (existing behavior)
        if ($this->shouldNotify($order)) {
            $message = "StitchHub: Your order for {$garmentType} has been created by {$designerName}. You'll receive updates as it progresses.";
            $this->send($order, $message);
        }

        // In-app + push notification for the designer
        $order->loadMissing('designer');
        if ($order->designer !== null) {
            $clientName = $order->client_name ?? 'A client';
            $this->notifications->send(
                user: $order->designer,
                type: NotificationType::OrderCreated,
                title: 'New Order',
                body: "{$clientName} placed an order for {$garmentType}",
                data: ['order_id' => $order->id],
                actionUrl: "/orders/{$order->id}",
            );
        }
    }

    /**
     * Notify the client when the order reaches key milestones.
     * Creates in-app notification for the client.
     */
    public function notifyStatusUpdate(Order $order, OrderStatus $newStatus): void
    {
        // SMS to client (existing behavior)
        if ($this->shouldNotify($order)) {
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

        // In-app + push notification for the client
        $order->loadMissing('client');
        if ($order->client !== null) {
            $statusLabel = ucwords(str_replace('_', ' ', $newStatus->value));
            $this->notifications->send(
                user: $order->client,
                type: NotificationType::OrderStatusChanged,
                title: 'Order Update',
                body: "Your order #{$order->reference} is now: {$statusLabel}",
                data: [
                    'order_id' => $order->id,
                    'status' => $newStatus->value,
                ],
                actionUrl: "/orders/{$order->id}",
            );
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
