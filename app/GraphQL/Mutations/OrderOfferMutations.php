<?php

declare(strict_types=1);

namespace App\GraphQL\Mutations;

use App\Models\Order;
use App\Models\User;
use App\Services\Order\OrderOfferService;
use Illuminate\Support\Facades\Auth;

/** The client or the designer answering the other's offer on an order. */
final readonly class OrderOfferMutations
{
    public function __construct(private OrderOfferService $offers) {}

    /**
     * @param  array{offerId: string}  $args
     */
    public function accept(mixed $root, array $args): Order
    {
        /** @var User $actor */
        $actor = Auth::user();

        return $this->offers->accept($args['offerId'], $actor);
    }

    /**
     * @param  array{offerId: string}  $args
     */
    public function decline(mixed $root, array $args): Order
    {
        /** @var User $actor */
        $actor = Auth::user();

        return $this->offers->decline($args['offerId'], $actor);
    }
}
