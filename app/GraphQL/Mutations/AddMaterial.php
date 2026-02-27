<?php

declare(strict_types=1);

namespace App\GraphQL\Mutations;

use App\Models\Order;
use App\Models\OrderMaterial;
use Illuminate\Validation\ValidationException;

final readonly class AddMaterial
{
    /**
     * @param  array{input: array{orderId: string, name: string, unitCost: int, quantity?: int}}  $args
     */
    public function __invoke(mixed $root, array $args): OrderMaterial
    {
        $input = $args['input'];
        $order = Order::findOrFail($input['orderId']);
        $user = auth()->user();

        if ($order->designer_id !== $user->id) {
            throw ValidationException::withMessages([
                'authorization' => ['Only the assigned designer can manage materials.'],
            ]);
        }

        return $order->materials()->create([
            'name' => $input['name'],
            'unit_cost' => $input['unitCost'],
            'quantity' => $input['quantity'] ?? 1,
        ]);
    }
}
