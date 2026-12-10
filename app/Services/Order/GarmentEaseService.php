<?php

declare(strict_types=1);

namespace App\Services\Order;

use App\Models\Order;
use App\Models\OrderGarmentEase;
use App\Models\User;
use App\Services\Measurement\UnitConverter;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * S3 - Per-order garment ease deltas.
 *
 * An ease is the designer's allowance for a single garment ("this Kaba
 * needs 1″ extra at the bust") and lives ON THE ORDER, not on the
 * client's body measurement-of-record. The client's `data_mm` stays
 * unchanged when an ease is set. When this order's measurements are
 * needed for cutting, the caller composes them via `applyEasesToMm`.
 *
 * Bound by the validation rules in `config('blueprint.measurement_fields')`
 * so a section/field that doesn't exist on the body schema can't be
 * referenced - keeps the ease + body shapes aligned.
 */
final class GarmentEaseService
{
    public function __construct(private UnitConverter $converter) {}

    /**
     * Upsert a single ease entry. Idempotent on (order, section, field) -
     * resetting the delta replaces the existing row. The note is
     * overwritten on every set; pass null to clear it.
     */
    public function setEase(
        Order $order,
        string $section,
        string $field,
        int $deltaMm,
        ?string $note,
        User $createdBy,
    ): OrderGarmentEase {
        $this->assertFieldKnown($section, $field);

        return DB::transaction(function () use ($order, $section, $field, $deltaMm, $note, $createdBy): OrderGarmentEase {
            return OrderGarmentEase::updateOrCreate(
                [
                    'order_id' => $order->id,
                    'section' => $section,
                    'field' => $field,
                ],
                [
                    'delta_mm' => $deltaMm,
                    'note' => $note,
                    'created_by_user_id' => $createdBy->id,
                ],
            );
        });
    }

    /**
     * Convenience: accept a delta in cm or inches and convert to mm.
     */
    public function setEaseFromUnit(
        Order $order,
        string $section,
        string $field,
        float $delta,
        string $unit,
        ?string $note,
        User $createdBy,
    ): OrderGarmentEase {
        $deltaMm = $this->converter->cmToMm(
            $unit === 'inches' ? $this->converter->inchesToCm($delta) : $delta,
        );

        return $this->setEase($order, $section, $field, $deltaMm, $note, $createdBy);
    }

    public function clearEase(Order $order, string $section, string $field): bool
    {
        return OrderGarmentEase::where('order_id', $order->id)
            ->where('section', $section)
            ->where('field', $field)
            ->delete() > 0;
    }

    /**
     * @return Collection<int, OrderGarmentEase>
     */
    public function listEases(Order $order): Collection
    {
        return OrderGarmentEase::where('order_id', $order->id)
            ->orderBy('section')
            ->orderBy('field')
            ->get();
    }

    /**
     * Apply the ease deltas on top of a body measurement payload. Pure
     * function - does not mutate `$bodyMm`. Eases for fields the body
     * has no value for are still applied (the body becomes 0 + delta in
     * mm) so the cutter sees an absolute number; missing baseline +
     * negative delta clamps to zero (you can't take in what isn't
     * there).
     *
     * @param  array<string, array<string, int|null>>  $bodyMm
     * @param  iterable<OrderGarmentEase>  $eases
     * @return array<string, array<string, int|null>>
     */
    public function applyEasesToMm(array $bodyMm, iterable $eases): array
    {
        $result = $bodyMm;
        foreach ($eases as $ease) {
            $section = $ease->section;
            $field = $ease->field;
            if (! isset($result[$section]) || ! is_array($result[$section])) {
                $result[$section] = [];
            }
            $base = $result[$section][$field] ?? 0;
            $sum = $base + $ease->delta_mm;
            $result[$section][$field] = max(0, $sum);
        }

        return $result;
    }

    /**
     * Reject section/field combos that aren't part of the canonical
     * measurement schema. (S-05 - every input has a typed contract.)
     */
    private function assertFieldKnown(string $section, string $field): void
    {
        $fields = config('blueprint.measurement_fields');
        if (! is_array($fields) || ! isset($fields[$section]) || ! is_array($fields[$section])) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'section' => ["Unknown measurement section: {$section}."],
            ]);
        }
        if (! in_array($field, $fields[$section], true)) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'field' => ["Unknown measurement field for section {$section}: {$field}."],
            ]);
        }
    }
}
