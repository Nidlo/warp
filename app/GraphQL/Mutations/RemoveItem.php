<?php

declare(strict_types=1);

namespace App\GraphQL\Mutations;

use App\Models\Order;
use App\Models\OrderItem;
use Illuminate\Validation\ValidationException;

final readonly class RemoveItem
{
    /**
     * Accepts `itemId` (canonical) or `materialId` (deprecated back-compat
     * alias still emitted by Lighthouse's removeMaterial alias field) so
     * the same resolver class handles both schema fields.
     *
     * @param  array{itemId?: string, materialId?: string}  $args
     */
    public function __invoke(mixed $root, array $args): bool
    {
        $id = $args['itemId'] ?? $args['materialId'] ?? null;
        if ($id === null) {
            throw ValidationException::withMessages([
                'itemId' => ['Missing item id.'],
            ]);
        }

        /** @var OrderItem $item */
        $item = OrderItem::with('order')->findOrFail($id);
        /** @var Order $order */
        $order = $item->order;
        $user = auth()->user();

        if ($order->designer_id !== $user->id) {
            throw ValidationException::withMessages([
                'authorization' => ['Only the assigned designer can manage cost-book items.'],
            ]);
        }

        return $item->delete();
    }
}
