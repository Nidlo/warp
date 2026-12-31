<?php

declare(strict_types=1);

namespace App\GraphQL\Mutations;

use App\Enums\OrderActivityKind;
use App\Models\BlueprintOption;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\User;
use App\Services\Order\OrderActivityService;
use Illuminate\Validation\ValidationException;

final readonly class AddItem
{
    public function __construct(private OrderActivityService $activities) {}

    /**
     * Maximum free-form metadata pairs on a single cost-book entry. Tight
     * enough to prevent abuse while still leaving room for the realistic
     * "supplier + colour + width + grade + notes" workflows designers
     * actually use.
     */
    private const METADATA_MAX_ENTRIES = 10;

    private const METADATA_LABEL_MAX = 60;

    private const METADATA_VALUE_MAX = 200;

    /**
     * @param  array{input: array{
     *     orderId: string,
     *     name: string,
     *     unitCost: int,
     *     quantity?: int,
     *     itemType?: string|null,
     *     description?: string|null,
     *     metadata?: array<int, array{label: string, value: string}>|null,
     * }}  $args
     */
    public function __invoke(mixed $root, array $args): OrderItem
    {
        $input = $args['input'];
        $order = Order::findOrFail($input['orderId']);
        /** @var User $user */
        $user = auth()->user();

        if ($order->designer_id !== $user->id) {
            throw ValidationException::withMessages([
                'authorization' => ['Only the assigned designer can manage cost-book items.'],
            ]);
        }

        // Default to 'material' so legacy clients calling addMaterial without
        // an itemType keep the historical behaviour after the rename.
        $itemType = $input['itemType'] ?? 'material';
        $this->assertItemTypeAllowed($itemType);

        $metadata = $this->normaliseMetadata($input['metadata'] ?? null);
        $description = isset($input['description']) ? trim($input['description']) : null;

        /** @var OrderItem $item */
        $item = $order->items()->create([
            'item_type' => $itemType,
            'name' => $input['name'],
            'description' => $description !== '' ? $description : null,
            'metadata' => $metadata,
            'unit_cost' => $input['unitCost'],
            'quantity' => $input['quantity'] ?? 1,
        ]);
        $this->activities->record($order, $user, OrderActivityKind::ItemAdded, $item->name, after: $item->total_cost);

        return $item;
    }

    private function assertItemTypeAllowed(string $itemType): void
    {
        $exists = BlueprintOption::query()
            ->where('category', 'item_type')
            ->where('value', $itemType)
            ->where('is_active', true)
            ->where('is_pending', false)
            ->exists();

        if (! $exists) {
            throw ValidationException::withMessages([
                'itemType' => ["{$itemType} isn't a known item type. Add it from the cost-book picker first."],
            ]);
        }
    }

    /**
     * @param  array<int, array{label?: mixed, value?: mixed}>|null  $metadata
     * @return array<int, array{label: string, value: string}>|null
     */
    private function normaliseMetadata(?array $metadata): ?array
    {
        if ($metadata === null || $metadata === []) {
            return null;
        }

        if (count($metadata) > self::METADATA_MAX_ENTRIES) {
            throw ValidationException::withMessages([
                'metadata' => [sprintf('Add at most %d extra details per item.', self::METADATA_MAX_ENTRIES)],
            ]);
        }

        $normalised = [];
        foreach ($metadata as $i => $entry) {
            $label = isset($entry['label']) && is_string($entry['label']) ? trim($entry['label']) : '';
            $value = isset($entry['value']) && is_string($entry['value']) ? trim($entry['value']) : '';

            if ($label === '' || $value === '') {
                continue;
            }

            if (mb_strlen($label) > self::METADATA_LABEL_MAX) {
                throw ValidationException::withMessages([
                    'metadata' => [sprintf('Detail label %d is too long (max %d characters).', $i + 1, self::METADATA_LABEL_MAX)],
                ]);
            }
            if (mb_strlen($value) > self::METADATA_VALUE_MAX) {
                throw ValidationException::withMessages([
                    'metadata' => [sprintf('Detail value %d is too long (max %d characters).', $i + 1, self::METADATA_VALUE_MAX)],
                ]);
            }

            $normalised[] = ['label' => $label, 'value' => $value];
        }

        return $normalised === [] ? null : $normalised;
    }
}
