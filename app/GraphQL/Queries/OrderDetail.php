<?php

declare(strict_types=1);

namespace App\GraphQL\Queries;

use App\Models\Order;
use Illuminate\Validation\ValidationException;

final readonly class OrderDetail
{
    /**
     * @param  array{id: string}  $args
     */
    public function __invoke(mixed $root, array $args): Order
    {
        $order = Order::with(['client', 'designer', 'updates.updatedBy', 'materials', 'measurement'])
            ->findOrFail($args['id']);

        $user = auth()->user();

        if ($order->client_id !== $user->id && $order->designer_id !== $user->id) {
            throw ValidationException::withMessages([
                'authorization' => ['You do not have access to this order.'],
            ]);
        }

        return $order;
    }
}
