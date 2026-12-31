<?php

declare(strict_types=1);

namespace App\Services\Order;

use App\Enums\OrderOfferState;
use App\Enums\OrderStatus;
use App\Models\Order;
use App\Models\OrderOffer;
use App\Models\User;
use GraphQL\Error\Error;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * The client and the order's designer agreeing a price and a deadline:
 * offers, counter-offers and their answers, and the designer's first
 * response to a new order. Every change locks the order first, so two
 * people answering at once can't both succeed.
 */
class OrderOfferService
{
    public const NOT_YOURS = "You can't answer this offer.";

    public const NOT_OPEN = 'This offer is no longer open. Refresh to see the latest one.';

    public const ABOVE_BUDGET = "That's above the client's budget. Send a counter-offer so they can agree to it.";

    public const DEADLINE_PASSED = 'The deadline must be today or later.';

    public const OFFERED_DEADLINE_PASSED = "This offer's deadline has passed. Send a new offer with a later one.";

    /**
     * Statuses at which either side may offer a new price. Ready is included
     * so last-minute changes can still be priced before delivery; a paused
     * order is renegotiated through its draft instead.
     */
    private const NEGOTIABLE_STATUSES = [
        OrderStatus::Pending,
        OrderStatus::Confirmed,
        OrderStatus::FabricReady,
        OrderStatus::Cutting,
        OrderStatus::Sewing,
        OrderStatus::Finishing,
        OrderStatus::Ready,
    ];

    public function __construct(
        private readonly OrderService $orders,
        private readonly OrderNotificationService $notifications,
        private readonly OrderActivityService $activities,
    ) {}

    /**
     * Designer responds to a pending order: accept (with an explicit
     * price), counter (an offer the client answers), or decline.
     *
     * @throws ValidationException
     */
    public function respondToOrder(
        Order $order,
        User $designer,
        string $action,
        ?int $counterPrice = null,
        ?string $counterMessage = null,
        ?string $declineReason = null,
        ?int $acceptedPrice = null,
    ): Order {
        if ($order->designer_id !== $designer->id) {
            throw ValidationException::withMessages([
                'authorization' => ['Only the assigned designer can perform this action.'],
            ]);
        }
        $this->assertPending($order);

        return match ($action) {
            'accept' => $this->acceptOrder($order, $designer, $acceptedPrice),
            'counter' => $this->counterOrder($order, $designer, $counterPrice, $counterMessage),
            'decline' => $this->declineOrder($order, $designer, $declineReason),
            default => throw ValidationException::withMessages([
                'action' => ["Invalid action '{$action}'. Must be accept, counter, or decline."],
            ]),
        };
    }

    /**
     * Either side offers a price, and optionally a new deadline. It takes
     * the place of any open offer. The agreed price, the deadline and the
     * status only change when the other side accepts.
     *
     * @throws ValidationException
     */
    public function proposePrice(
        Order $order,
        User $actor,
        int $amount,
        ?string $message = null,
        ?string $deadline = null,
    ): Order {
        $this->assertParticipant($order, $actor);

        if ($amount <= 0) {
            throw ValidationException::withMessages([
                'amount' => ['Proposed price must be greater than zero.'],
            ]);
        }
        $offeredDeadline = $deadline !== null ? $this->parseDeadline($deadline) : null;

        [$updated, $offer] = DB::transaction(function () use ($order, $actor, $amount, $message, $offeredDeadline): array {
            $locked = $this->lock($order->id);
            $this->assertNegotiable($locked);

            $previous = $locked->openOffer()->first();
            $previous?->update([
                'state' => $this->isFromClient($locked, $previous) === ($actor->id === $locked->client_id)
                    ? OrderOfferState::Closed
                    : OrderOfferState::Countered,
            ]);

            $offer = $locked->offers()->create([
                'author_id' => $actor->id,
                'amount' => $amount,
                'deadline' => $offeredDeadline,
                'message' => $message,
                'state' => OrderOfferState::Open,
            ]);

            $locked->updates()->create([
                'from_status' => $locked->status,
                'to_status' => $locked->status,
                'notes' => $message ?? 'Price proposed: '.$this->terms($offer).'.',
                'updated_by' => $actor->id,
            ]);

            return [$locked->refresh(), $offer];
        });

        $this->notifications->notifyPriceProposed($updated, $actor, $offer);

        return $updated;
    }

    /**
     * Accept one specific offer, which must be the open one from the other
     * side. Its price and deadline become the agreed ones; a pending order
     * is confirmed, and any later status stays where it is.
     *
     * @throws ValidationException
     */
    public function accept(string $offerId, User $actor): Order
    {
        [$order, $offer] = DB::transaction(function () use ($offerId, $actor): array {
            [$order, $offer] = $this->answerable($offerId, $actor, 'You cannot accept your own price proposal.');
            $this->assertNegotiable($order);
            if ($offer->deadline !== null && $this->hasEnded($offer->deadline)) {
                throw new Error(self::OFFERED_DEADLINE_PASSED);
            }

            $before = $this->activities->snapshot($order);
            $offer->update(['state' => OrderOfferState::Accepted]);
            $order->update([
                'confirmed_price' => $offer->amount,
                'deadline' => $offer->deadline ?? $order->deadline,
            ]);
            $this->activities->recordChanges($order, $actor, $before);

            if ($order->status === OrderStatus::Pending) {
                return [
                    $this->orders->transition($order, OrderStatus::Confirmed, $actor, 'Price agreed at '.$this->terms($offer).'.'),
                    $offer,
                ];
            }

            $order->updates()->create([
                'from_status' => $order->status,
                'to_status' => $order->status,
                'notes' => 'Price renegotiated to '.$this->terms($offer).'.',
                'updated_by' => $actor->id,
            ]);

            return [$order->refresh(), $offer];
        });

        $this->notifications->notifyPriceAccepted($order, $actor, $offer);

        return $order;
    }

    /** Turn down the open offer from the other side. The order itself stays as it is. */
    public function decline(string $offerId, User $actor): Order
    {
        [$order, $offer] = DB::transaction(function () use ($offerId, $actor): array {
            [$order, $offer] = $this->answerable($offerId, $actor, "You can't decline your own offer.");
            $offer->update(['state' => OrderOfferState::Declined]);

            return [$order, $offer];
        });

        $this->notifications->notifyOfferDeclined($order, $actor, $offer);

        return $order->refresh();
    }

    /**
     * Accept whatever offer is open, for app versions that don't name one.
     *
     * @throws ValidationException
     */
    public function acceptProposedPrice(Order $order, User $actor): Order
    {
        $this->assertParticipant($order, $actor);
        $this->assertNegotiable($order);

        $offer = $order->openOffer()->first();
        if ($offer === null) {
            throw ValidationException::withMessages([
                'order' => ['No outstanding price proposal to accept.'],
            ]);
        }

        return $this->accept($offer->id, $actor);
    }

    /**
     * Designer confirms at an explicit price: anything up to the client's
     * maximum budget, or exactly what the client has on offer, which accepts
     * that offer. More than that needs the client's agreement. An order with
     * no client account has nobody to agree, so it isn't capped.
     *
     * @throws ValidationException
     */
    private function acceptOrder(Order $order, User $designer, ?int $acceptedPrice): Order
    {
        if ($acceptedPrice === null || $acceptedPrice <= 0) {
            throw ValidationException::withMessages([
                'acceptedPrice' => ['A valid accepted price is required to confirm the order.'],
            ]);
        }

        $offer = $order->openOffer()->first();
        if ($offer !== null && $offer->amount === $acceptedPrice && $this->isFromClient($order, $offer)) {
            return $this->accept($offer->id, $designer);
        }

        return DB::transaction(function () use ($order, $designer, $acceptedPrice): Order {
            $locked = $this->lock($order->id);
            $this->assertPending($locked);
            if ($locked->client_id !== null && $locked->budget_max !== null && $acceptedPrice > $locked->budget_max) {
                throw ValidationException::withMessages(['acceptedPrice' => [self::ABOVE_BUDGET]]);
            }

            $locked->closeOpenOffer();
            $locked->update(['confirmed_price' => $acceptedPrice]);

            return $this->orders->transition(
                $locked,
                OrderStatus::Confirmed,
                $designer,
                "Designer accepted at {$acceptedPrice} pesewas.",
            );
        });
    }

    /**
     * @throws ValidationException
     */
    private function counterOrder(Order $order, User $designer, ?int $counterPrice, ?string $counterMessage): Order
    {
        if ($counterPrice === null || $counterPrice <= 0) {
            throw ValidationException::withMessages([
                'counterPrice' => ['A valid counter price is required.'],
            ]);
        }

        return $this->proposePrice($order, $designer, $counterPrice, $counterMessage);
    }

    /**
     * @throws ValidationException
     */
    private function declineOrder(Order $order, User $designer, ?string $reason): Order
    {
        $order->update(['decline_reason' => $reason]);

        return $this->orders->transition($order, OrderStatus::Declined, $designer, $reason ?? 'Designer declined the order.');
    }

    /**
     * The offer and its locked order, once the actor is known to be the one
     * it was made to and it is still open. An unknown offer and someone
     * else's get the same answer.
     *
     * @return array{Order, OrderOffer}
     *
     * @throws ValidationException
     */
    private function answerable(string $offerId, User $actor, string $ownOfferMessage): array
    {
        $orderId = Str::isUuid($offerId) ? OrderOffer::query()->whereKey($offerId)->value('order_id') : null;
        if ($orderId === null) {
            throw new Error(self::NOT_YOURS);
        }

        $order = $this->lock($orderId);
        $offer = $order->offers()->findOrFail($offerId);
        $actorIsClient = $order->client_id === $actor->id;
        if (! $actorIsClient && $order->designer_id !== $actor->id) {
            throw new Error(self::NOT_YOURS);
        }
        if ($offer->state !== OrderOfferState::Open) {
            throw new Error(self::NOT_OPEN);
        }
        if ($this->isFromClient($order, $offer) === $actorIsClient) {
            throw ValidationException::withMessages(['authorization' => [$ownOfferMessage]]);
        }

        return [$order, $offer];
    }

    private function lock(string $orderId): Order
    {
        return Order::query()->lockForUpdate()->findOrFail($orderId);
    }

    private function isFromClient(Order $order, OrderOffer $offer): bool
    {
        return $offer->author_id !== null && $offer->author_id === $order->client_id;
    }

    /** The offered price, and the deadline when there is one, as the timeline words them. */
    private function terms(OrderOffer $offer): string
    {
        $price = 'GHS '.number_format($offer->amount / 100, 2);

        return $offer->deadline !== null ? "{$price}, ready by {$offer->deadlineLabel()}" : $price;
    }

    /**
     * @throws ValidationException
     */
    private function parseDeadline(string $deadline): Carbon
    {
        try {
            $parsed = Carbon::parse($deadline)->utc();
        } catch (\Throwable) {
            throw ValidationException::withMessages(['deadline' => ['The deadline is not a valid date.']]);
        }
        if ($this->hasEnded($parsed)) {
            throw ValidationException::withMessages(['deadline' => [self::DEADLINE_PASSED]]);
        }

        return $parsed;
    }

    /** A deadline day lasts 24 hours from the stored midnight, wherever the sender is. */
    private function hasEnded(Carbon $deadline): bool
    {
        return $deadline->copy()->addDay()->isPast();
    }

    /**
     * @throws ValidationException
     */
    private function assertParticipant(Order $order, User $user): void
    {
        if ($order->client_id !== $user->id && $order->designer_id !== $user->id) {
            throw ValidationException::withMessages([
                'authorization' => ['Only participants of this order can perform this action.'],
            ]);
        }
    }

    /**
     * @throws ValidationException
     */
    private function assertPending(Order $order): void
    {
        /** @var OrderStatus $status */
        $status = $order->status;
        if ($status !== OrderStatus::Pending) {
            throw ValidationException::withMessages([
                'status' => ["Order must be in 'pending' status. Current: '{$status->value}'."],
            ]);
        }
    }

    /**
     * @throws ValidationException
     */
    private function assertNegotiable(Order $order): void
    {
        /** @var OrderStatus $status */
        $status = $order->status;
        if (! in_array($status, self::NEGOTIABLE_STATUSES, true)) {
            throw ValidationException::withMessages([
                'status' => ["Price cannot be (re)negotiated while the order is '{$status->value}'."],
            ]);
        }
    }
}
