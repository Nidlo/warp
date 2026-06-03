<?php

declare(strict_types=1);

namespace App\GraphQL\Mutations;

use App\Models\Order;
use App\Services\Order\OrderService;

/**
 * Either party (client or designer) puts a price on the table at any
 * non-terminal status up through Finishing. Overwrites any prior
 * outstanding proposal - latest wins. confirmed_price + order status
 * don't change here; that's the acceptProposedPrice step.
 */
final readonly class ProposeOrderPrice
{
    public function __construct(
        private OrderService $orderService,
    ) {}

    /**
     * @param  array{input: array{orderId: string, amount: int, message?: string}}  $args
     */
    public function __invoke(mixed $_, array $args): Order
    {
        $input = $args['input'];
        $order = Order::findOrFail($input['orderId']);
        $actor = auth()->user();

        return $this->orderService->proposePrice(
            order: $order,
            actor: $actor,
            amount: (int) $input['amount'],
            message: $input['message'] ?? null,
        );
    }
}
