<?php

declare(strict_types=1);

namespace App\GraphQL\Mutations;

use App\Models\Order;
use App\Services\Order\OrderService;

final readonly class CancelOrder
{
    public function __construct(
        private OrderService $orderService,
    ) {}

    /**
     * @param  array{orderId: string, reason?: string}  $args
     */
    public function __invoke(mixed $root, array $args): Order
    {
        $order = Order::findOrFail($args['orderId']);
        $actor = auth()->user();

        return $this->orderService->cancelOrder(
            order: $order,
            actor: $actor,
            reason: $args['reason'] ?? null,
        );
    }
}
