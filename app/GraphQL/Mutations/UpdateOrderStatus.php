<?php

declare(strict_types=1);

namespace App\GraphQL\Mutations;

use App\Enums\OrderStatus;
use App\Models\Order;
use App\Services\Media\MediaValidator;
use App\Services\Order\OrderService;
use Illuminate\Validation\ValidationException;

final readonly class UpdateOrderStatus
{
    public function __construct(
        private OrderService $orderService,
        private MediaValidator $validator,
    ) {}

    /**
     * @param  array{input: array{orderId: string, status: string, notes?: string, photos?: \Illuminate\Http\UploadedFile[], acceptUnpaidDeposit?: bool}}  $args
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

        // Mime-sniff every status-update photo before handing them to the
        // OrderService — same gate as standalone uploads.
        foreach ($input['photos'] ?? [] as $i => $photo) {
            $this->validator->validateImage($photo, "photos.{$i}");
        }

        return $this->orderService->updateOrderStatus(
            order: $order,
            designer: $designer,
            newStatus: $newStatus,
            notes: $input['notes'] ?? null,
            photoFiles: $input['photos'] ?? null,
            acceptUnpaidDeposit: $input['acceptUnpaidDeposit'] ?? false,
        );
    }
}
