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
     * Also creates an in-app notification for the designer, and - new -
     * an in-app notification for the client when `client_id` is set. The
     * old code only sent SMS to walk-in phones and a bell to the
     * designer; a linked client got no in-app entry, so the bell never
     * lit up for orders the designer parked on them.
     */
    public function notifyOrderCreated(Order $order): void
    {
        $garmentType = $order->blueprint['garment_type'] ?? 'garment';
        $designerName = $order->designer?->full_name ?? 'your designer';

        // SMS to client (existing behavior)
        if ($this->shouldNotify($order)) {
            $message = "Nidlo: Your order for {$garmentType} has been created by {$designerName}. You'll receive updates as it progresses.";
            $this->send($order, $message);
        }

        // In-app + push notification for the designer
        $order->loadMissing(['designer', 'client']);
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

        // In-app + push notification for the client when they're linked.
        // Walk-in orders (client_phone only, no client_id) skip this -
        // there's no user account to push to until they sign up.
        if ($order->client !== null) {
            $this->notifications->send(
                user: $order->client,
                type: NotificationType::OrderCreated,
                title: 'New Order',
                body: "{$designerName} created an order for you: {$garmentType}",
                data: ['order_id' => $order->id],
                actionUrl: "/orders/{$order->id}",
            );
        }
    }

    /**
     * Notify the other party when the order reaches key milestones.
     *
     * Routing rule: notify whoever did NOT initiate the change. A client
     * confirming delivery shouldn't get a "your order is delivered" push
     * back at them (they just did it), but the designer needs to know.
     * Same for designer-driven transitions: notify the client, never the
     * designer who just clicked the button.
     *
     * Backwards compatible: `$actor === null` falls back to the legacy
     * "notify the client" behavior so existing callers stay green.
     */
    public function notifyStatusUpdate(
        Order $order,
        OrderStatus $newStatus,
        ?User $actor = null,
    ): void {
        $order->loadMissing(['client', 'designer']);

        $actorIsClient = $actor !== null
            && $order->client_id !== null
            && $actor->id === $order->client_id;

        // Default route: when no actor is given (legacy / system-driven
        // transitions) OR the designer drove it, notify the client. When
        // the client themselves triggered it, flip the route and notify
        // the designer instead.
        $notifyClient = ! $actorIsClient;
        $notifyDesigner = $actorIsClient;

        // External SMS to the client - the channel still matters when the
        // designer drove the change AND for walk-in orders without an app
        // account. When the client themselves triggered the transition
        // they obviously know already, so suppress the SMS to them.
        if ($notifyClient && $this->shouldNotify($order)) {
            $message = match ($newStatus) {
                OrderStatus::FabricReady => 'Nidlo: Great news! The fabric for your order is ready. Production is starting soon.',
                OrderStatus::Ready => 'Nidlo: Your order is ready! Tap the link to confirm once you receive it.',
                OrderStatus::Delivered => 'Nidlo: Your order has been delivered. Thank you for choosing Nidlo!',
                OrderStatus::Cancelled => 'Nidlo: Your order has been cancelled. Contact your designer for more details.',
                default => null,
            };

            if ($message !== null) {
                $this->send($order, $message);
            }
        }

        $statusLabel = ucwords(str_replace('_', ' ', $newStatus->value));
        // Hoist once so phpstan only sees one undefined-property access
        // against the Order model (the rest of the uses are on a plain
        // string).
        $reference = $order->reference;

        if ($notifyClient && $order->client !== null) {
            $body = $newStatus === OrderStatus::Ready
                ? "Your order #{$reference} is ready. Tap to confirm once you receive it."
                : "Your order #{$reference} is now: {$statusLabel}";
            $this->notifications->send(
                user: $order->client,
                type: NotificationType::OrderStatusChanged,
                title: 'Order Update',
                body: $body,
                data: [
                    'order_id' => $order->id,
                    'status' => $newStatus->value,
                ],
                actionUrl: "/orders/{$order->id}",
            );
        }

        if ($notifyDesigner && $order->designer !== null) {
            // client_name is populated for internal orders; for regular
            // orders the designer recognises the order by reference, so
            // "Your client" is fine when the column is null. Avoids the
            // User::$full_name accessor (not a declared property,
            // unfriendly to phpstan).
            $clientName = $order->client_name ?: 'Your client';
            $body = $newStatus === OrderStatus::Delivered
                ? "{$clientName} confirmed delivery of order #{$reference}"
                : "{$clientName} updated order #{$reference} to: {$statusLabel}";
            $this->notifications->send(
                user: $order->designer,
                type: NotificationType::OrderStatusChanged,
                title: 'Order Update',
                body: $body,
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
            $message = "Nidlo: Your order has been updated. Changes: {$summary}.";
            $this->send($order, $message);
        } elseif (! $isDesignerEdit) {
            // Notify designer
            $order->loadMissing('designer');
            $designerPhone = $order->designer?->phone;
            if ($designerPhone !== null && $designerPhone !== '') {
                $clientName = $order->client_name ?? $editedBy->full_name ?? 'your client';
                $message = "Nidlo: {$clientName} updated their order. Changes: {$summary}.";
                try {
                    $this->sms->send(
                        $designerPhone,
                        $this->appendOrderLink($order, $message),
                    );
                } catch (\Throwable $e) {
                    Log::warning('Failed to send order edit SMS to designer', [
                        'order_id' => $order->id,
                        'error' => $e->getMessage(),
                    ]);
                }
            }
        }
    }

    /**
     * Notify the designer when a client proposes a (new) price on the
     * order. Designers no longer use proposeOrderPrice themselves: they
     * write confirmed_price directly through updateOrder and the client
     * sees the change via notifyConfirmedPriceUpdated, so the proposal
     * notification only ever fans out client -> designer.
     *
     * Dispatch failures are logged and swallowed so the proposal
     * mutation succeeds even when the notification stack is down (S-13).
     */
    public function notifyPriceProposed(
        Order $order,
        User $proposer,
        int $amountPesewas,
    ): void {
        $order->loadMissing(['designer', 'client']);
        /** @var User|null $designer */
        $designer = $order->designer;
        /** @var User|null $client */
        $client = $order->client;
        $amountGhs = number_format($amountPesewas / 100, 2);

        if ($order->designer_id === $proposer->id) {
            return;
        }

        $clientFullName = $client !== null
            ? trim(($client->first_name ?? '').' '.($client->last_name ?? ''))
            : '';
        $clientName = $order->client_name ?: ($clientFullName ?: 'A client');
        if ($designer !== null) {
            try {
                $this->notifications->send(
                    user: $designer,
                    type: NotificationType::OrderStatusChanged,
                    title: 'Client proposed a new price',
                    body: "{$clientName} proposed GHS {$amountGhs} for this order.",
                    data: ['order_id' => $order->id, 'amount_pesewas' => $amountPesewas],
                    actionUrl: "/orders/{$order->id}",
                );
            } catch (\Throwable $e) {
                Log::warning('Failed to dispatch price-proposed notification', [
                    'order_id' => $order->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }
    }

    /**
     * Notify the proposer that their counter-party accepted the new
     * price. Only the linked-user path; walk-in SMS is skipped because
     * the proposer initiated the request and already knows what they
     * asked for.
     */
    public function notifyPriceAccepted(
        Order $order,
        User $acceptor,
        int $confirmedPricePesewas,
    ): void {
        $order->loadMissing(['designer', 'client']);
        /** @var User|null $designer */
        $designer = $order->designer;
        /** @var User|null $client */
        $client = $order->client;
        $isDesignerAccepting = $order->designer_id === $acceptor->id;
        $proposer = $isDesignerAccepting ? $client : $designer;
        if ($proposer === null) {
            return;
        }

        $amountGhs = number_format($confirmedPricePesewas / 100, 2);
        $acceptorClientFullName = $client !== null
            ? trim(($client->first_name ?? '').' '.($client->last_name ?? ''))
            : '';
        $acceptorDesignerFullName = $designer !== null
            ? trim(($designer->first_name ?? '').' '.($designer->last_name ?? ''))
            : '';
        $acceptorName = $isDesignerAccepting
            ? ($acceptorDesignerFullName ?: 'The designer')
            : ($order->client_name ?: ($acceptorClientFullName ?: 'The client'));

        try {
            $this->notifications->send(
                user: $proposer,
                type: NotificationType::OrderStatusChanged,
                title: 'New price accepted',
                body: "{$acceptorName} accepted GHS {$amountGhs} as the agreed price.",
                data: ['order_id' => $order->id, 'amount_pesewas' => $confirmedPricePesewas],
                actionUrl: "/orders/{$order->id}",
            );
        } catch (\Throwable $e) {
            Log::warning('Failed to dispatch price-accepted notification', [
                'order_id' => $order->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Notify the client when the designer changes the agreed price on the
     * order directly. Designers are authoritative on price, so this is the
     * one-shot heads-up - the client doesn't approve, they just learn what
     * the new agreed amount is and can propose a counter if they want.
     *
     * Walk-in clients (no client_id) fall back to SMS so a parked order's
     * recipient still hears that the price moved.
     */
    public function notifyConfirmedPriceUpdated(
        Order $order,
        User $designer,
        int $newPricePesewas,
    ): void {
        $order->loadMissing(['designer', 'client']);
        /** @var User|null $loadedDesigner */
        $loadedDesigner = $order->designer;
        /** @var User|null $client */
        $client = $order->client;
        $designerFullName = $loadedDesigner !== null
            ? trim(($loadedDesigner->first_name ?? '').' '.($loadedDesigner->last_name ?? ''))
            : '';
        $designerName = $designerFullName ?: 'Your designer';
        $amountGhs = number_format($newPricePesewas / 100, 2);

        if ($client !== null) {
            try {
                $this->notifications->send(
                    user: $client,
                    type: NotificationType::OrderStatusChanged,
                    title: 'Agreed price updated',
                    body: "{$designerName} set the agreed price to GHS {$amountGhs}.",
                    data: ['order_id' => $order->id, 'amount_pesewas' => $newPricePesewas],
                    actionUrl: "/orders/{$order->id}",
                );
            } catch (\Throwable $e) {
                Log::warning('Failed to dispatch confirmed-price-updated notification', [
                    'order_id' => $order->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        if ($this->shouldNotify($order)) {
            $message = "Nidlo: {$designerName} set the agreed price to GHS {$amountGhs}.";
            $this->send($order, $message);
        }
    }

    private function shouldNotify(Order $order): bool
    {
        return $order->client_phone !== null && $order->client_phone !== '';
    }

    /**
     * Append the order's deep-link URL to an SMS body so the recipient
     * can tap straight through. Matches the " View: {url}" suffix the
     * general NotificationService::composeSmsMessage uses, so both SMS
     * paths render identically in the user's messages app.
     */
    private function appendOrderLink(Order $order, string $message): string
    {
        $base = rtrim((string) config('app.frontend_url'), '/');

        return "{$message} View: {$base}/orders/{$order->id}";
    }

    private function send(Order $order, string $message): void
    {
        try {
            $this->sms->send(
                $order->client_phone,
                $this->appendOrderLink($order, $message),
            );
        } catch (\Throwable $e) {
            Log::warning('Failed to send order SMS notification', [
                'order_id' => $order->id,
                'error' => $e->getMessage(),
            ]);
        }
    }
}
