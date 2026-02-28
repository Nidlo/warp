<?php

declare(strict_types=1);

namespace App\Services\Payment;

use App\Models\PlatformFeeOverride;

class FeeService
{
    /**
     * Get the fee rate for a designer (percentage, 0-100).
     * Checks for per-designer override, falls back to default config.
     */
    public function getFeeRate(string $designerId): int
    {
        $override = PlatformFeeOverride::where('designer_id', $designerId)->first();

        if ($override !== null) {
            return $override->rate;
        }

        return (int) config('fees.default_rate', 10);
    }

    /**
     * Calculate the platform fee for a given amount.
     *
     * @param  int  $amountInPesewas  The gross amount
     * @param  string  $designerId  The designer receiving the payout
     * @return array{fee: int, rate: int, net: int}
     */
    public function calculateFee(int $amountInPesewas, string $designerId): array
    {
        $rate = $this->getFeeRate($designerId);
        $fee = (int) ceil($amountInPesewas * $rate / 100);

        // Enforce minimum fee
        $minimumFee = (int) config('fees.minimum_fee', 100);
        $fee = max($fee, $minimumFee);

        // Fee cannot exceed the amount
        $fee = min($fee, $amountInPesewas);

        $net = $amountInPesewas - $fee;

        return [
            'fee' => $fee,
            'rate' => $rate,
            'net' => $net,
        ];
    }
}
