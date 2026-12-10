<?php

declare(strict_types=1);

namespace App\Services\Measurement;

use InvalidArgumentException;

/**
 * Pure conversion between the three units measurement values can travel in:
 *
 *   - mm  (canonical integer storage - to be enabled in Sprint 1B)
 *   - cm  (current `measurements.data` JSONB representation, also Fitscan's
 *         response unit)
 *   - in  (default frontend display unit per the Nidlo measurement-of-record
 *         brief)
 *
 * This service is the single source of truth for the conversion math. Both
 * the GraphQL boundary and any future migration that backfills `data_mm`
 * from existing `data` should call through here so a rounding-policy change
 * in one place doesn't leave the other behind.
 */
final class UnitConverter
{
    public const CM_PER_INCH = 2.54;

    public const MM_PER_CM = 10.0;

    /**
     * Convert a value between any pair of supported units.
     */
    public function convert(float $value, string $from, string $to): float
    {
        if ($from === $to) {
            return $value;
        }

        $cm = $this->toCm($value, $from);

        return $this->fromCm($cm, $to);
    }

    public function cmToInches(float $cm): float
    {
        return $cm / self::CM_PER_INCH;
    }

    public function inchesToCm(float $inches): float
    {
        return $inches * self::CM_PER_INCH;
    }

    public function cmToMm(float $cm): int
    {
        return (int) round($cm * self::MM_PER_CM);
    }

    public function mmToCm(float $mm): float
    {
        return $mm / self::MM_PER_CM;
    }

    public function inchesToMm(float $inches): int
    {
        return $this->cmToMm($this->inchesToCm($inches));
    }

    public function mmToInches(float $mm): float
    {
        return $this->cmToInches($this->mmToCm($mm));
    }

    /**
     * @param  array<string, mixed>  $data  Nested measurement payload (section → field → value)
     * @return array<string, array<string, int|null>>
     */
    public function payloadToMm(array $data, string $sourceUnit): array
    {
        $result = [];
        foreach ($data as $section => $fields) {
            if (! is_array($fields)) {
                continue;
            }
            $sectionOut = [];
            foreach ($fields as $field => $value) {
                if ($value === null || $value === '') {
                    $sectionOut[$field] = null;

                    continue;
                }
                if (! is_numeric($value)) {
                    continue;
                }
                $cm = $this->toCm((float) $value, $sourceUnit);
                $sectionOut[$field] = $this->cmToMm($cm);
            }
            $result[$section] = $sectionOut;
        }

        return $result;
    }

    private function toCm(float $value, string $unit): float
    {
        return match ($unit) {
            'cm' => $value,
            'inches' => $this->inchesToCm($value),
            'mm' => $this->mmToCm($value),
            default => throw new InvalidArgumentException("Unsupported source unit: {$unit}"),
        };
    }

    private function fromCm(float $cm, string $unit): float
    {
        return match ($unit) {
            'cm' => $cm,
            'inches' => $this->cmToInches($cm),
            'mm' => (float) $this->cmToMm($cm),
            default => throw new InvalidArgumentException("Unsupported target unit: {$unit}"),
        };
    }
}
