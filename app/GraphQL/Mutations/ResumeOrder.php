<?php

declare(strict_types=1);

namespace App\GraphQL\Mutations;

use App\Models\Order;
use App\Services\Order\OrderService;
use Illuminate\Support\Facades\Auth;

final readonly class ResumeOrder
{
    public function __construct(
        private OrderService $orders,
    ) {}

    /**
     * @param  array{input: array{orderId: string, deadline: string, blueprint?: array<string, mixed>, budgetMin?: int, budgetMax?: int, note?: string}}  $args
     */
    public function __invoke(mixed $root, array $args): Order
    {
        $input = $args['input'];
        $order = Order::findOrFail($input['orderId']);

        return $this->orders->resume(
            order: $order,
            actor: Auth::user(),
            newDeadline: $input['deadline'],
            blueprint: $input['blueprint'] ?? null,
            budgetMin: isset($input['budgetMin']) ? (int) $input['budgetMin'] : null,
            budgetMax: isset($input['budgetMax']) ? (int) $input['budgetMax'] : null,
            note: $input['note'] ?? null,
        );
    }
}
