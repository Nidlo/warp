<?php

declare(strict_types=1);

namespace App\Concerns;

use App\Models\SystemSetting;
use Illuminate\Support\Facades\Crypt;
use Throwable;

/**
 * Shared "DB override with config fallback" plumbing for admin-mutable
 * runtime settings. Reads are boot-safe: a missing/unmigrated DB (CI,
 * `package:discover`) makes `SystemSetting::get` throw, which we swallow
 * and treat as "no override" so the caller falls back to config/.env.
 * Secrets are encrypted at rest with the app key.
 */
trait ResolvesRuntimeSettings
{
    /**
     * Stored non-secret value for a key, or null when unset / unreachable.
     */
    protected function storedSetting(string $key): ?string
    {
        try {
            $value = SystemSetting::get($key);
        } catch (Throwable) {
            return null;
        }

        return is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * Stored secret value, decrypted. A legacy plaintext value (written
     * before encryption was introduced) is returned verbatim so reads
     * never hard-fail during the transition.
     */
    protected function storedSecret(string $key): ?string
    {
        $raw = $this->storedSetting($key);
        if ($raw === null) {
            return null;
        }

        try {
            return Crypt::decryptString($raw);
        } catch (Throwable) {
            return $raw;
        }
    }

    protected function putSecret(string $key, string $value): void
    {
        SystemSetting::put($key, Crypt::encryptString(trim($value)));
    }

    /**
     * Which source backs a key right now: a DB override or the .env/config
     * default. Drives the "currently using .env" badge in the admin UI.
     *
     * @return 'database'|'env'
     */
    protected function sourceFor(string $key): string
    {
        return $this->storedSetting($key) !== null ? 'database' : 'env';
    }
}
