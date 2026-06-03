<?php

declare(strict_types=1);

namespace App\GraphQL\Mutations;

use App\Models\Order;
use App\Services\Order\OrderService;

final readonly class RespondToOrder
{
    public function __construct(
        private OrderService $orderService,
    ) {}

    /**
     * @param  array{input: array{orderId: string, action: string, counterPrice?: int, counterMessage?: string, declineReason?: string, acceptedPrice?: int}}  $args
     */
    public function __invoke(mixed $_, array $args): Order
    {
        $input = $args['input'];
        $order = Order::findOrFail($input['orderId']);
        $designer = auth()->user();

        return $this->orderService->respondToOrder(
            order: $order,
            designer: $designer,
            action: $input['action'],
            counterPrice: isset($input['counterPrice']) ? (int) $input['counterPrice'] : null,
            counterMessage: $input['counterMessage'] ?? null,
            declineReason: $input['declineReason'] ?? null,
            acceptedPrice: isset($input['acceptedPrice']) ? (int) $input['acceptedPrice'] : null,
        );
    }
}
