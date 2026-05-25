<?php

declare(strict_types=1);

namespace App\Services\Payment;

use App\Models\SystemSetting;

/**
 * Read-side accessor for the global surcharge default. Sits between
 * SurchargeService and the SystemSetting key/value store so a stale
 * value (or a key that was never set) falls back to the constants
 * here rather than crashing or silently returning 0. The settings
 * page writes via SystemSetting::put() which busts the 1h cache.
 */
final readonly class SurchargeDefaults
{
    /** SystemSetting key for the global surcharge default. */
    public const SETTING_KEY = 'payment.surcharge.default';

    /** Fallback bps when neither a country row nor a SystemSetting exists. */
    public const FALLBACK_BPS = 200;

    /** Fallback cap when neither a country row nor a SystemSetting exists. */
    public const FALLBACK_CAP_PESEWAS = 2000;

    public function __construct(
        public int $nidloMarginBps,
        public int $nidloMarginCapPesewas,
    ) {}

    public static function load(): self
    {
        $value = SystemSetting::get(self::SETTING_KEY);

        if (! is_array($value)) {
            return new self(self::FALLBACK_BPS, self::FALLBACK_CAP_PESEWAS);
        }

        return new self(
            nidloMarginBps: (int) ($value['nidlo_margin_bps'] ?? self::FALLBACK_BPS),
            nidloMarginCapPesewas: (int) ($value['nidlo_margin_cap_pesewas'] ?? self::FALLBACK_CAP_PESEWAS),
        );
    }
}
