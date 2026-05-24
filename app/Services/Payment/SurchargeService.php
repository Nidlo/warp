<?php

declare(strict_types=1);

namespace App\Services\Payment;

use App\Models\DesignerPaymentSurchargeRate;
use App\Models\PaymentSurchargeRate;
use Illuminate\Support\Facades\Cache;

/**
 * Computes the Nidlo service fee added on top of a link.amount when
 * the customer pays. The gateway's own deposit/withdrawal fees are
 * NOT modelled here - the gateway adds its deposit fee on top of our
 * charge at checkout, and the withdrawal fee is debited from our
 * wallet on payout. The margin we collect funds that withdrawal fee
 * plus a small platform spread.
 *
 * Precedence: per-designer override > country baseline > 0 (no
 * surcharge). A missing or inactive country row means no surcharge
 * is added; this is the safe default for a country we haven't
 * rolled out fees for yet.
 */
class SurchargeService
{
    private const COUNTRY_CACHE_TTL = 300;

    /**
     * @return array{
     *   nidloMarginPesewas: int,
     *   totalChargedPesewas: int,
     *   marginRateBps: int,
     *   marginCapPesewas: int,
     * }
     */
    public function calculate(int $linkAmountPesewas, string $countryCode, ?string $designerId = null): array
    {
        [$rateBps, $capPesewas] = $this->resolveRate($countryCode, $designerId);

        if ($rateBps <= 0) {
            return [
                'nidloMarginPesewas' => 0,
                'totalChargedPesewas' => $linkAmountPesewas,
                'marginRateBps' => 0,
                'marginCapPesewas' => 0,
            ];
        }

        // Ceil so the platform never under-recovers by a fractional
        // pesewa on small amounts.
        $rawMargin = (int) ceil($linkAmountPesewas * $rateBps / 10_000);
        $margin = min($rawMargin, $capPesewas);

        return [
            'nidloMarginPesewas' => $margin,
            'totalChargedPesewas' => $linkAmountPesewas + $margin,
            'marginRateBps' => $rateBps,
            'marginCapPesewas' => $capPesewas,
        ];
    }

    /**
     * @return array{0: int, 1: int} [bps, cap]
     */
    private function resolveRate(string $countryCode, ?string $designerId): array
    {
        $country = $this->countryRate($countryCode);

        if ($country === null) {
            return [0, 0];
        }

        if ($designerId === null) {
            return [$country->nidlo_margin_bps, $country->nidlo_margin_cap_pesewas];
        }

        $override = DesignerPaymentSurchargeRate::query()
            ->where('designer_id', $designerId)
            ->first();

        if ($override === null) {
            return [$country->nidlo_margin_bps, $country->nidlo_margin_cap_pesewas];
        }

        return [
            $override->nidlo_margin_bps ?? $country->nidlo_margin_bps,
            $override->nidlo_margin_cap_pesewas ?? $country->nidlo_margin_cap_pesewas,
        ];
    }

    private function countryRate(string $countryCode): ?PaymentSurchargeRate
    {
        // Cache: country rates change very rarely (admin action) and
        // every payment touches this row, so a 5-min TTL is fine.
        return Cache::remember(
            "payment_surcharge_rate:{$countryCode}",
            self::COUNTRY_CACHE_TTL,
            fn () => PaymentSurchargeRate::query()
                ->where('country_code', $countryCode)
                ->where('is_active', true)
                ->first(),
        );
    }
}
