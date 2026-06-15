<?php

declare(strict_types=1);

namespace App\Services\Messaging;

use App\Concerns\ResolvesRuntimeSettings;
use App\Models\SystemSetting;

/**
 * Resolves how many days of outbound-message logs to keep before the
 * daily prune deletes them. Admin override (`messaging.retention_days` in
 * `system_settings`) wins over `config('messaging.retention_days')`,
 * which defaults to 30. Clamped to a minimum of 1 day so the prune can
 * never be configured to wipe same-day rows.
 */
class MessagingRetentionSettings
{
    use ResolvesRuntimeSettings;

    public const MIN_DAYS = 1;

    public function days(): int
    {
        $stored = $this->storedSetting('messaging.retention_days');
        $days = $stored !== null
            ? (int) $stored
            : (int) config('messaging.retention_days', 30);

        return max(self::MIN_DAYS, $days);
    }

    public function setDays(int $days): void
    {
        SystemSetting::put('messaging.retention_days', (string) max(self::MIN_DAYS, $days));
    }

    /**
     * @return 'database'|'env'
     */
    public function source(): string
    {
        return $this->sourceFor('messaging.retention_days');
    }
}
