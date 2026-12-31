<?php

declare(strict_types=1);

namespace App\GraphQL\Mutations;

use App\Models\Order;
use App\Services\Order\OrderOfferService;

/**
 * The OTHER party (not the proposer) accepts the outstanding proposal.
 * Updates confirmed_price; advances Pending to Confirmed; leaves later
 * statuses where they are (so mid-flight renegotiation doesn't reset
 * the production timeline).
 */
final readonly class AcceptProposedPrice
{
    public function __construct(
        private OrderOfferService $offers,
    ) {}

    /**
     * @param  array{orderId: string}  $args
     */
    public function __invoke(mixed $_, array $args): Order
    {
        $order = Order::findOrFail($args['orderId']);
        $actor = auth()->user();

        return $this->offers->acceptProposedPrice($order, $actor);
    }
}
