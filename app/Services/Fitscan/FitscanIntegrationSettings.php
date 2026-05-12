<?php

declare(strict_types=1);

namespace App\Services\Fitscan;

use App\Models\SystemSetting;

/**
 * Resolves the Fitscan integration credentials (base URL + admin API
 * key) with a "DB first, config fallback" precedence. The admin can
 * mutate these from `/admin/system/fitscan-integration` without a
 * redeploy; the .env values remain a legacy fallback so existing
 * deployments don't break on the first request after this rolls out.
 *
 * Storage keys (in `system_settings`):
 *   fitscan.base_url        — string, defaults to config('services.fitscan.url')
 *   fitscan.admin_api_key   — string, defaults to config('services.fitscan.admin_api_key')
 */
class FitscanIntegrationSettings
{
    private const SETTING_BASE_URL = 'fitscan.base_url';

    private const SETTING_ADMIN_API_KEY = 'fitscan.admin_api_key';

    public function baseUrl(): string
    {
        $stored = SystemSetting::get(self::SETTING_BASE_URL);
        if (is_string($stored) && $stored !== '') {
            return rtrim($stored, '/');
        }

        return rtrim((string) config('services.fitscan.url', ''), '/');
    }

    public function adminApiKey(): string
    {
        $stored = SystemSetting::get(self::SETTING_ADMIN_API_KEY);
        if (is_string($stored) && $stored !== '') {
            return $stored;
        }

        return (string) config('services.fitscan.admin_api_key', '');
    }

    /**
     * True when both URL and key are populated (from either DB or env).
     * The Filament page uses this to render the "fully configured"
     * green check before letting the admin run a Test Connection.
     */
    public function isConfigured(): bool
    {
        return $this->baseUrl() !== '' && $this->adminApiKey() !== '';
    }

    public function setBaseUrl(string $url): void
    {
        $url = rtrim(trim($url), '/');
        SystemSetting::put(self::SETTING_BASE_URL, $url);
    }

    public function setAdminApiKey(string $key): void
    {
        SystemSetting::put(self::SETTING_ADMIN_API_KEY, trim($key));
    }

    /**
     * Generate a fresh 64-hex-char key, store it, and return it so the
     * admin can copy it to the fitscan service host. The key is shown
     * once on the dashboard right after generation; subsequent reads
     * still work but the UI gates display behind a "Show key" toggle.
     */
    public function regenerateAdminApiKey(): string
    {
        $key = bin2hex(random_bytes(32));
        $this->setAdminApiKey($key);

        return $key;
    }
}
