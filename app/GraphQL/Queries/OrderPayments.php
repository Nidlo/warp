<?php

declare(strict_types=1);

namespace App\GraphQL\Queries;

use App\Models\Order;
use App\Models\Payment;
use Illuminate\Database\Eloquent\Collection;

final readonly class OrderPayments
{
    /**
     * @param  array{orderId: string}  $args
     * @return Collection<int, Payment>
     */
    public function __invoke(mixed $root, array $args): Collection
    {
        /** @var \App\Models\User $user */
        $user = auth()->user();
        $order = Order::findOrFail($args['orderId']);

        // Only order participants can view payments
        if ($order->client_id !== $user->id && $order->designer_id !== $user->id) {
            abort(403, 'Only order participants can view payments.');
        }

        return $order->payments()->orderBy('created_at', 'desc')->get();
    }
}
