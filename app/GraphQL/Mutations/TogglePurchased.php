<?php

declare(strict_types=1);

namespace App\GraphQL\Mutations;

use App\Enums\OrderActivityKind;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\User;
use App\Services\Order\OrderActivityService;
use Illuminate\Validation\ValidationException;

final readonly class TogglePurchased
{
    public function __construct(private OrderActivityService $activities) {}

    /**
     * Accepts `itemId` (canonical) or `materialId` (deprecated alias kept
     * for one release after the order_materials → order_items rename).
     *
     * @param  array{itemId?: string, materialId?: string}  $args
     */
    public function __invoke(mixed $root, array $args): OrderItem
    {
        $id = $args['itemId'] ?? $args['materialId'] ?? null;
        if ($id === null) {
            throw ValidationException::withMessages([
                'itemId' => ['Missing item id.'],
            ]);
        }

        $item = OrderItem::with('order')->findOrFail($id);
        /** @var User $user */
        $user = auth()->user();

        if ($item->order->designer_id !== $user->id) {
            throw ValidationException::withMessages([
                'authorization' => ['Only the assigned designer can manage cost-book items.'],
            ]);
        }

        $item->update(['is_purchased' => ! $item->is_purchased]);
        /** @var Order $order */
        $order = $item->order;
        $this->activities->record($order, $user, OrderActivityKind::ItemPurchased, $item->name, after: (bool) $item->is_purchased);

        return $item->refresh();
    }
}
