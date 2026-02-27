<?php

declare(strict_types=1);

namespace App\GraphQL\Mutations;

use App\Models\OrderMaterial;
use Illuminate\Validation\ValidationException;

final readonly class TogglePurchased
{
    /**
     * @param  array{materialId: string}  $args
     */
    public function __invoke(mixed $root, array $args): OrderMaterial
    {
        $material = OrderMaterial::with('order')->findOrFail($args['materialId']);
        $user = auth()->user();

        if ($material->order->designer_id !== $user->id) {
            throw ValidationException::withMessages([
                'authorization' => ['Only the assigned designer can manage materials.'],
            ]);
        }

        $material->update(['is_purchased' => ! $material->is_purchased]);

        return $material->refresh();
    }
}
