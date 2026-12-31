<?php

declare(strict_types=1);

namespace App\Services\Order;

use App\Enums\NotificationType;
use App\Enums\OrderStatus;
use App\Models\Order;
use App\Models\OrderOffer;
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
        $designerName = $order->organization?->name ?? $order->designer?->full_name ?? 'your designer';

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
        $reference = $order->displayReference();

        if ($notifyClient && $order->client !== null) {
            $body = $newStatus === OrderStatus::Ready
                ? "Your order {$reference} is ready. Tap to confirm once you receive it."
                : "Order {$reference} is now {$statusLabel}";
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
                ? "{$clientName} confirmed delivery of order {$reference}"
                : "{$clientName} updated order {$reference} to {$statusLabel}";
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
        $order->loadMissing(['client', 'designer']);
        $recipient = $isDesignerEdit ? $order->client : $order->designer;

        if ($isDesignerEdit && $this->shouldNotify($order)) {
            $this->send($order, "Nidlo: Your order has been updated. Changes: {$summary}.");
        }

        if ($recipient !== null) {
            $reference = $order->displayReference();
            $editorName = $isDesignerEdit ? 'Your designer' : ($order->client_name ?: 'Your client');
            $this->notifications->send(
                user: $recipient,
                type: NotificationType::OrderStatusChanged,
                title: 'Order updated',
                body: "{$editorName} updated order {$reference}. Changes: {$summary}.",
                data: ['order_id' => $order->id],
                actionUrl: "/orders/{$order->id}",
            );
        }
    }

    /**
     * Tell the other side of the order about a new offer. A walk-in client
     * has no account to answer from, so nothing is sent to them.
     */
    public function notifyPriceProposed(Order $order, User $proposer, OrderOffer $offer): void
    {
        $fromDesigner = $order->designer_id === $proposer->id;
        $verb = $fromDesigner ? 'offered' : 'proposed';

        $this->notifyOtherSide(
            $order,
            $proposer,
            $offer,
            $fromDesigner ? 'New offer from your designer' : 'Client proposed a new price',
            "{$this->partyName($order, $proposer)} {$verb} {$this->offerTerms($offer)} for this order.",
        );
    }

    /** Tell an offer's author that the other side accepted it. */
    public function notifyPriceAccepted(Order $order, User $acceptor, OrderOffer $offer): void
    {
        $agreed = $offer->deadline !== null ? 'as the agreed price and deadline' : 'as the agreed price';

        $this->notifyOtherSide(
            $order,
            $acceptor,
            $offer,
            'New price accepted',
            "{$this->partyName($order, $acceptor)} accepted {$this->offerTerms($offer)} {$agreed}.",
        );
    }

    /** Tell an offer's author that the other side turned it down. */
    public function notifyOfferDeclined(Order $order, User $decliner, OrderOffer $offer): void
    {
        $this->notifyOtherSide(
            $order,
            $decliner,
            $offer,
            'Offer declined',
            "{$this->partyName($order, $decliner)} declined your offer of {$this->offerTerms($offer)}. You can send another.",
        );
    }

    private function notifyOtherSide(Order $order, User $actor, OrderOffer $offer, string $title, string $body): void
    {
        $order->loadMissing(['designer', 'client']);
        /** @var User|null $recipient */
        $recipient = $order->designer_id === $actor->id ? $order->client : $order->designer;
        if ($recipient === null) {
            return;
        }

        $this->sendUpdate($order, $recipient, $title, $body, ['amount_pesewas' => $offer->amount]);
    }

    /** Tell both sides that Nidlo declined the order because the designer never answered. */
    public function notifyUnansweredDeclined(Order $order, bool $refunding): void
    {
        $order->loadMissing(['client', 'designer', 'organization']);
        /** @var User|null $client */
        $client = $order->client;
        /** @var User|null $designer */
        $designer = $order->designer;
        $reference = $order->displayReference();

        if ($client !== null) {
            $name = $order->organization->name ?? ($designer !== null ? $this->partyName($order, $designer) : 'The designer');
            $refund = $refunding ? ' Your payment is being refunded.' : '';
            $this->sendUpdate(
                $order,
                $client,
                'Order declined',
                "{$name} didn't respond to order {$reference} in time, so it was declined.{$refund} You can order from another designer.",
            );
        }

        if ($designer !== null) {
            $this->sendUpdate(
                $order,
                $designer,
                'Order closed',
                "Order {$reference} was declined because you didn't respond in time.",
            );
        }
    }

    /** Tell the designer that an order still waits for them, and for how long. */
    public function notifyResponseNeeded(Order $order): void
    {
        $order->loadMissing('designer');
        /** @var User|null $designer */
        $designer = $order->designer;
        if ($designer === null) {
            return;
        }

        $this->sendUpdate(
            $order,
            $designer,
            'Order waiting for your response',
            "Respond to order {$order->displayReference()} within ".config('orders.response_window_hours').' hours, or it will be declined.',
        );
    }

    /**
     * Failures are logged and swallowed, so the change stands even when
     * notifications are down.
     *
     * @param  array<string, mixed>  $data
     */
    private function sendUpdate(Order $order, User $recipient, string $title, string $body, array $data = []): void
    {
        try {
            $this->notifications->send(
                user: $recipient,
                type: NotificationType::OrderStatusChanged,
                title: $title,
                body: $body,
                data: ['order_id' => $order->id, ...$data],
                actionUrl: "/orders/{$order->id}",
            );
        } catch (\Throwable $e) {
            Log::warning('Failed to dispatch order notification', [
                'order_id' => $order->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    private function partyName(Order $order, User $party): string
    {
        $fullName = trim(($party->first_name ?? '').' '.($party->last_name ?? ''));

        return $order->designer_id === $party->id
            ? ($fullName ?: 'The designer')
            : ($order->client_name ?: ($fullName ?: 'The client'));
    }

    private function offerTerms(OrderOffer $offer): string
    {
        $price = 'GHS '.number_format($offer->amount / 100, 2);

        return $offer->deadline !== null ? "{$price}, ready by {$offer->deadlineLabel()}," : $price;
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

    /**
     * Direct SMS is only for walk-in clients with no account. A linked
     * client hears through NotificationService, which follows their
     * channel choices and quiet hours.
     */
    private function shouldNotify(Order $order): bool
    {
        return $order->client_id === null && $order->client_phone !== null && $order->client_phone !== '';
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
