<?php

declare(strict_types=1);

namespace App\GraphQL\Mutations;

use App\Models\Order;
use App\Services\Order\OrderOfferService;

final readonly class ConfirmOrder
{
    public function __construct(
        private OrderOfferService $offers,
    ) {}

    /**
     * @param  array{orderId: string}  $args
     */
    public function __invoke(mixed $root, array $args): Order
    {
        $order = Order::findOrFail($args['orderId']);
        $client = auth()->user();

        return $this->offers->acceptProposedPrice($order, $client);
    }
}
