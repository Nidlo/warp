<?php

declare(strict_types=1);

namespace App\GraphQL\Mutations;

use App\Models\BlueprintDraft;
use App\Models\Order;
use App\Services\Order\OrderService;
use Illuminate\Support\Facades\Auth;

final readonly class PauseOrder
{
    public function __construct(
        private OrderService $orders,
    ) {}

    /**
     * @param  array{orderId: string, reason: string}  $args
     */
    public function __invoke(mixed $root, array $args): BlueprintDraft
    {
        $order = Order::findOrFail($args['orderId']);

        return $this->orders->pause($order, Auth::user(), $args['reason']);
    }
}
