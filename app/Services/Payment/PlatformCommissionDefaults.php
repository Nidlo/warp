<?php

declare(strict_types=1);

namespace App\Services\Payment;

use App\Models\SystemSetting;

/**
 * Read-side accessor for the platform commission default (deducted
 * from the designer's payout). Cascade:
 *
 *   per-designer override (platform_fee_overrides)
 *      ↓
 *   THIS DEFAULT (system_settings → config/fees.php → fallback constants)
 *
 * Set rate=0 in the admin "Platform commission (defaults)" page to
 * disable the commission entirely so designers receive in full. The
 * minimum-fee floor is only applied when rate > 0; with rate=0 the
 * floor is skipped so we don't accidentally claw back 1 GHS from a
 * "designer keeps everything" policy.
 */
final readonly class PlatformCommissionDefaults
{
    public const SETTING_KEY = 'platform.commission.default';

    public const FALLBACK_RATE_PERCENT = 10;

    public const FALLBACK_MINIMUM_PESEWAS = 100;

    public function __construct(
        public int $ratePercent,
        public int $minimumPesewas,
    ) {}

    public static function load(): self
    {
        $value = SystemSetting::get(self::SETTING_KEY);

        if (! is_array($value)) {
            return new self(
                ratePercent: (int) config('fees.default_rate', self::FALLBACK_RATE_PERCENT),
                minimumPesewas: (int) config('fees.minimum_fee', self::FALLBACK_MINIMUM_PESEWAS),
            );
        }

        return new self(
            ratePercent: (int) ($value['rate_percent'] ?? config('fees.default_rate', self::FALLBACK_RATE_PERCENT)),
            minimumPesewas: (int) ($value['minimum_pesewas'] ?? config('fees.minimum_fee', self::FALLBACK_MINIMUM_PESEWAS)),
        );
    }
}
