<?php

declare(strict_types=1);

namespace App\GraphQL\Queries;

use App\Models\Order;
use Illuminate\Validation\ValidationException;

final readonly class OrderProfitSummary
{
    /**
     * @param  array{orderId: string}  $args
     */
    public function __invoke(mixed $root, array $args): array
    {
        $order = Order::with('materials')->findOrFail($args['orderId']);
        $user = auth()->user();

        if ($order->designer_id !== $user->id) {
            throw ValidationException::withMessages([
                'authorization' => ['Only the assigned designer can view profit summary.'],
            ]);
        }

        $materials = $order->materials;
        $totalMaterialCost = $materials->sum(fn ($m) => $m->unit_cost * $m->quantity);
        $confirmedPrice = $order->confirmed_price ?? 0;
        $profit = $confirmedPrice - $totalMaterialCost;

        return [
            'totalMaterialCost' => $totalMaterialCost,
            'confirmedPrice' => $confirmedPrice,
            'profit' => $profit,
            'marginPercent' => $confirmedPrice > 0
                ? round(($profit / $confirmedPrice) * 100, 1)
                : 0.0,
            'materialCount' => $materials->count(),
            'purchasedCount' => $materials->where('is_purchased', true)->count(),
        ];
    }
}
