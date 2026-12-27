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
    private const MAX_PROGRESS_PHOTOS = 5;

    public function __construct(
        private OrderService $orderService,
        private MediaValidator $validator,
    ) {}

    /**
     * @param  array{input: array{orderId: string, status: string, notes?: string, photos?: \Illuminate\Http\UploadedFile[], acceptUnpaidDeposit?: bool, stepId?: string}}  $args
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

        $photos = $input['photos'] ?? [];
        if (count($photos) > self::MAX_PROGRESS_PHOTOS) {
            throw ValidationException::withMessages([
                'photos' => ['You can attach up to '.self::MAX_PROGRESS_PHOTOS.' progress photos per update.'],
            ]);
        }

        foreach ($photos as $i => $photo) {
            $this->validator->validateImage($photo, "photos.{$i}");
        }

        return $this->orderService->updateOrderStatus(
            order: $order,
            designer: $designer,
            newStatus: $newStatus,
            notes: $input['notes'] ?? null,
            photoFiles: $input['photos'] ?? null,
            acceptUnpaidDeposit: $input['acceptUnpaidDeposit'] ?? false,
            stepId: $input['stepId'] ?? null,
        );
    }
}
