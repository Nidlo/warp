<?php

declare(strict_types=1);

namespace App\GraphQL\Mutations;

use App\Models\Order;
use App\Models\OrderGarmentEase;
use App\Models\User;
use App\Services\Order\GarmentEaseService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

final readonly class SetOrderGarmentEase
{
    public function __construct(
        private GarmentEaseService $easeService,
    ) {}

    /**
     * @param  array{input: array{
     *     orderId: string,
     *     section: string,
     *     field: string,
     *     deltaMm?: int,
     *     delta?: float,
     *     unit?: string,
     *     note?: ?string,
     * }}  $args
     */
    public function __invoke(mixed $root, array $args): OrderGarmentEase
    {
        $input = $args['input'];

        /** @var User $user */
        $user = Auth::user();
        $order = Order::findOrFail($input['orderId']);

        // Garment ease is a tailoring decision - only the assigned
        // designer can set it. (B-LV-07 - authorization in the resolver
        // before the service runs.)
        if ($order->designer_id !== $user->id) {
            throw ValidationException::withMessages([
                'orderId' => ['Only the designer assigned to this order can set garment ease.'],
            ]);
        }

        $hasMm = array_key_exists('deltaMm', $input) && $input['deltaMm'] !== null;
        $hasUnit = array_key_exists('delta', $input) && $input['delta'] !== null;

        if (! $hasMm && ! $hasUnit) {
            throw ValidationException::withMessages([
                'input' => ['Provide either deltaMm or (delta + unit).'],
            ]);
        }

        if ($hasMm) {
            return $this->easeService->setEase(
                order: $order,
                section: $input['section'],
                field: $input['field'],
                deltaMm: (int) $input['deltaMm'],
                note: $input['note'] ?? null,
                createdBy: $user,
            );
        }

        $unit = $input['unit'] ?? 'cm';
        if (! in_array($unit, ['cm', 'inches'], true)) {
            throw ValidationException::withMessages([
                'unit' => ["Unit must be 'cm' or 'inches'."],
            ]);
        }

        return $this->easeService->setEaseFromUnit(
            order: $order,
            section: $input['section'],
            field: $input['field'],
            delta: (float) $input['delta'],
            unit: $unit,
            note: $input['note'] ?? null,
            createdBy: $user,
        );
    }
}
