<?php

declare(strict_types=1);

namespace App\GraphQL\Mutations;

use App\Models\Order;
use App\Models\User;
use App\Services\Order\GarmentEaseService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

final readonly class ClearOrderGarmentEase
{
    public function __construct(
        private GarmentEaseService $easeService,
    ) {}

    /**
     * @param  array{orderId: string, section: string, field: string}  $args
     */
    public function __invoke(mixed $root, array $args): bool
    {
        /** @var User $user */
        $user = Auth::user();
        $order = Order::findOrFail($args['orderId']);

        if ($order->designer_id !== $user->id) {
            throw ValidationException::withMessages([
                'orderId' => ['Only the designer assigned to this order can clear garment ease.'],
            ]);
        }

        return $this->easeService->clearEase(
            order: $order,
            section: $args['section'],
            field: $args['field'],
        );
    }
}
