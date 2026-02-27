<?php

declare(strict_types=1);

namespace App\GraphQL\Mutations;

use App\Models\Order;
use App\Services\Order\OrderService;

final readonly class ConfirmDelivery
{
    public function __construct(
        private OrderService $orderService,
    ) {}

    /**
     * @param  array{orderId: string}  $args
     */
    public function __invoke(mixed $root, array $args): Order
    {
        $order = Order::findOrFail($args['orderId']);
        $client = auth()->user();

        return $this->orderService->confirmDelivery($order, $client);
    }
}
