<?php

declare(strict_types=1);

namespace App\GraphQL\Queries;

use App\Models\Payout;
use Illuminate\Support\Collection;

class OrderPayouts
{
    /**
     * @return Collection<int, Payout>
     */
    public function __invoke(mixed $root, array $args): Collection
    {
        return Payout::where('order_id', $args['orderId'])
            ->orderBy('created_at', 'desc')
            ->get();
    }
}
