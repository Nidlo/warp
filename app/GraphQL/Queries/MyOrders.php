<?php

declare(strict_types=1);

namespace App\GraphQL\Queries;

use App\Enums\OrderStatus;
use App\Models\Order;

final readonly class MyOrders
{
    /**
     * @param  array{status?: string, first?: int, page?: int}  $args
     */
    public function __invoke(mixed $root, array $args): array
    {
        $user = auth()->user();
        $first = $args['first'] ?? 20;
        $page = $args['page'] ?? 1;

        $query = Order::where(function ($q) use ($user) {
            $q->where('client_id', $user->id)
                ->orWhere('designer_id', $user->id);
        })
            // Eager-load payment relations so OrderType.paymentSummary
            // doesn't fire 2N extra queries per page when clients with
            // many orders ask for it (audit BE-C8). Combined with the
            // disabled query-complexity cap from BE-C7 this was a trivial
            // DoS vector - now it's a single JOIN.
            ->with(['client', 'designer', 'payments', 'externalPayments'])
            ->orderByDesc('created_at');

        if (! empty($args['status'])) {
            $status = OrderStatus::tryFrom($args['status']);
            if ($status) {
                $query->where('status', $status);
            }
        }

        $paginated = $query->paginate(perPage: $first, page: $page);

        $lastItem = $paginated->lastItem();

        return [
            'data' => $paginated->items(),
            'paginatorInfo' => [
                'count' => $paginated->count(),
                'hasMorePages' => $paginated->hasMorePages(),
                'endCursor' => $lastItem !== null ? (string) $lastItem : null,
            ],
        ];
    }
}
