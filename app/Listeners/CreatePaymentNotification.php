<?php

declare(strict_types=1);

namespace App\Listeners;

use App\Enums\NotificationType;
use App\Enums\PaymentStatus;
use App\Events\PaymentStatusChanged;
use App\Services\Notification\NotificationService;

class CreatePaymentNotification
{
    public function __construct(
        private readonly NotificationService $notificationService,
    ) {}

    public function handle(PaymentStatusChanged $event): void
    {
        $payment = $event->payment;

        // Only notify on successful payments
        if ($payment->status !== PaymentStatus::Success) {
            return;
        }

        $payment->loadMissing(['order.designer', 'order.client', 'payer']);

        $order = $payment->order;
        if ($order === null) {
            return;
        }

        $designer = $order->designer;
        if ($designer === null) {
            return;
        }

        $amountGhs = number_format($payment->amount / 100, 2);
        $payerName = $payment->payer?->full_name ?? 'A client';

        // Notify the designer that payment was received
        $this->notificationService->send(
            user: $designer,
            type: NotificationType::PaymentReceived,
            title: 'Payment Received',
            body: "{$payerName} paid GHS {$amountGhs} for order {$order->displayReference()}",
            data: [
                'order_id' => $order->id,
                'payment_id' => $payment->id,
                'amount' => $payment->amount,
            ],
            actionUrl: "/orders/{$order->id}",
        );

        // Notify the client that payment was confirmed
        $client = $order->client;
        if ($client !== null && $client->id !== $designer->id) {
            $this->notificationService->send(
                user: $client,
                type: NotificationType::PaymentConfirmed,
                title: 'Payment Confirmed',
                body: "Your payment of GHS {$amountGhs} for order {$order->displayReference()} was confirmed",
                data: [
                    'order_id' => $order->id,
                    'payment_id' => $payment->id,
                    'amount' => $payment->amount,
                ],
                actionUrl: "/orders/{$order->id}",
            );
        }
    }
}
