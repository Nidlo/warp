<?php

declare(strict_types=1);

namespace App\GraphQL\Mutations;

use App\Enums\OrderStatus;
use App\Models\Order;
use App\Services\Order\OrderService;
use Illuminate\Validation\ValidationException;

final readonly class UpdateOrderStatus
{
    public function __construct(
        private OrderService $orderService,
    ) {}

    /**
     * @param  array{input: array{orderId: string, status: string, notes?: string, photos?: \Illuminate\Http\UploadedFile[]}}  $args
     */
    public function __invoke(mixed $root, array $args): Order
    {
        $input = $args['input'];
        $order = Order::findOrFail($input['orderId']);
        $designer = auth()->user();

        $newStatus = OrderStatus::tryFrom($input['status']);
        if ($newStatus === null) {
            throw ValidationException::withMessages([
                'status' => ["Invalid status '{$input['status']}'."],
            ]);
        }

        return $this->orderService->updateOrderStatus(
            order: $order,
            designer: $designer,
            newStatus: $newStatus,
            notes: $input['notes'] ?? null,
            photoFiles: $input['photos'] ?? null,
        );
    }
}
