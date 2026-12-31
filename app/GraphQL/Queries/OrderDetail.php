<?php

declare(strict_types=1);

namespace App\GraphQL\Queries;

use App\Enums\AtelierPermission;
use App\Models\Order;
use Illuminate\Validation\ValidationException;

final readonly class OrderDetail
{
    /**
     * @param  array{id: string}  $args
     */
    public function __invoke(mixed $root, array $args): Order
    {
        $order = Order::with([
            'client',
            'designer',
            'updates.updatedBy',
            'materials',
            'measurement',
            // BE-C8: paymentSummary computes from these - without eager
            // loading, it issues 2 extra SELECTs every time the field is
            // requested.
            'payments',
            'externalPayments',
        ])->findOrFail($args['id']);

        $user = auth()->user();

        $isParty = $order->client_id === $user->id || $order->designer_id === $user->id;
        if (! $isParty
            && ! $order->organization?->allows($user, AtelierPermission::ViewOrders)
            && ! $order->assignments()->open()->where('user_id', $user->id)->exists()) {
            throw ValidationException::withMessages([
                'authorization' => ['You do not have access to this order.'],
            ]);
        }

        return $order;
    }
}
