<?php

declare(strict_types=1);

namespace App\GraphQL\Queries;

use App\Models\Order;
use Illuminate\Validation\ValidationException;

final readonly class OrderProfitSummary
{
    /**
     * @param  array{orderId: string}  $args
     * @return array<string, mixed>
     */
    public function __invoke(mixed $root, array $args): array
    {
        $order = Order::with('items')->findOrFail($args['orderId']);
        $user = auth()->user();

        if ($order->designer_id !== $user->id) {
            throw ValidationException::withMessages([
                'authorization' => ['Only the assigned designer can view profit summary.'],
            ]);
        }

        $items = $order->items;
        $totalItemCost = $items->sum(fn ($i) => $i->unit_cost * $i->quantity);
        $confirmedPrice = $order->confirmed_price ?? 0;
        $profit = $confirmedPrice - $totalItemCost;

        return [
            // Both keys point at the same number - `totalItemCost` is the
            // canonical name post-rename, `totalMaterialCost` stays as the
            // deprecated alias for one release.
            'totalItemCost' => $totalItemCost,
            'totalMaterialCost' => $totalItemCost,
            'confirmedPrice' => $confirmedPrice,
            'profit' => $profit,
            'marginPercent' => $confirmedPrice > 0
                ? round(($profit / $confirmedPrice) * 100, 1)
                : 0.0,
            'itemCount' => $items->count(),
            'materialCount' => $items->count(),
            'purchasedCount' => $items->where('is_purchased', true)->count(),
        ];
    }
}
