<?php

declare(strict_types=1);

namespace App\GraphQL\Mutations;

use App\Models\Order;
use App\Services\Order\OrderOfferService;

/**
 * Either party (client or designer) offers a price, and optionally a new
 * deadline, at any status up through Ready. It takes the place of any open
 * offer. The agreed price, deadline and status only change on acceptance.
 */
final readonly class ProposeOrderPrice
{
    public function __construct(
        private OrderOfferService $offers,
    ) {}

    /**
     * @param  array{input: array{orderId: string, amount: int, message?: string, deadline?: string}}  $args
     */
    public function __invoke(mixed $_, array $args): Order
    {
        $input = $args['input'];
        $order = Order::findOrFail($input['orderId']);
        $actor = auth()->user();

        return $this->offers->proposePrice(
            order: $order,
            actor: $actor,
            amount: (int) $input['amount'],
            message: $input['message'] ?? null,
            deadline: $input['deadline'] ?? null,
        );
    }
}
