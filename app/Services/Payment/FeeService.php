<?php

declare(strict_types=1);

namespace App\Services\Payment;

use App\Models\PlatformFeeOverride;

class FeeService
{
    /**
     * Get the fee rate for a designer (percentage, 0-100). Cascade:
     * per-designer override > admin-managed default (SystemSetting)
     * > config/fees.php > fallback constant.
     */
    public function getFeeRate(string $designerId): int
    {
        $override = PlatformFeeOverride::where('designer_id', $designerId)->first();

        if ($override !== null) {
            return $override->rate;
        }

        return PlatformCommissionDefaults::load()->ratePercent;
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

        // rate=0 is the "designer keeps everything" policy. Skip the
        // minimum-fee floor entirely so we don't claw back the floor
        // value on a deliberately-zero rate.
        if ($rate === 0) {
            return [
                'fee' => 0,
                'rate' => 0,
                'net' => $amountInPesewas,
            ];
        }

        $fee = (int) ceil($amountInPesewas * $rate / 100);

        $minimumFee = PlatformCommissionDefaults::load()->minimumPesewas;
        $fee = max($fee, $minimumFee);

        // Fee cannot exceed the amount
        $fee = min($fee, $amountInPesewas);

        return [
            'fee' => $fee,
            'rate' => $rate,
            'net' => $amountInPesewas - $fee,
        ];
    }
}
