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
 * Precedence cascade:
 *   1. Per-designer override (if any field set, the rest fall through
 *      to the country baseline)
 *   2. Country row in payment_surcharge_rates with is_active=true
 *   3. Global default from SystemSetting (payment.surcharge.default),
 *      editable from the "Service fees (defaults)" admin page
 *
 * An inactive country row (is_active=false) is treated as "deliberately
 * disabled for this country" - it short-circuits the cascade with a
 * zero surcharge instead of falling through to the global default.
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
        // Inactive-country sentinel: a row exists but is_active=false
        // means "intentionally disabled" - short-circuit with zero
        // instead of falling through to the global default.
        if ($this->countryIsExplicitlyDisabled($countryCode)) {
            return [0, 0];
        }

        $country = $this->countryRate($countryCode);

        if ($country === null) {
            // No country-specific row: fall through to the global
            // default. SurchargeDefaults itself has constant
            // fallbacks if even the SystemSetting key is unset.
            $defaults = SurchargeDefaults::load();
            [$bps, $cap] = [$defaults->nidloMarginBps, $defaults->nidloMarginCapPesewas];
        } else {
            [$bps, $cap] = [$country->nidlo_margin_bps, $country->nidlo_margin_cap_pesewas];
        }

        if ($designerId === null) {
            return [$bps, $cap];
        }

        $override = DesignerPaymentSurchargeRate::query()
            ->where('designer_id', $designerId)
            ->first();

        if ($override === null) {
            return [$bps, $cap];
        }

        return [
            $override->nidlo_margin_bps ?? $bps,
            $override->nidlo_margin_cap_pesewas ?? $cap,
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

    private function countryIsExplicitlyDisabled(string $countryCode): bool
    {
        return Cache::remember(
            "payment_surcharge_rate_disabled:{$countryCode}",
            self::COUNTRY_CACHE_TTL,
            fn (): bool => PaymentSurchargeRate::query()
                ->where('country_code', $countryCode)
                ->where('is_active', false)
                ->exists(),
        );
    }
}
