<?php

declare(strict_types=1);

namespace App\GraphQL\Queries;

use App\Models\Order;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Validation\ValidationException;

final readonly class OrderTimeline
{
    /**
     * @param  array{orderId: string}  $args
     */
    public function __invoke(mixed $root, array $args): Collection
    {
        $order = Order::findOrFail($args['orderId']);
        $user = auth()->user();

        if ($order->client_id !== $user->id && $order->designer_id !== $user->id) {
            throw ValidationException::withMessages([
                'authorization' => ['You do not have access to this order.'],
            ]);
        }

        return $order->updates()->with('updatedBy')->orderBy('created_at')->get();
    }
}
