<?php

declare(strict_types=1);

namespace App\Services\Fitscan;

use App\Models\SystemSetting;
use Illuminate\Validation\ValidationException;

/**
 * Resolves the Fitscan integration credentials (base URL + admin API
 * key) with a "DB first, config fallback" precedence. The admin can
 * mutate these from `/admin/system/fitscan-integration` without a
 * redeploy; the .env values remain a legacy fallback so existing
 * deployments don't break on the first request after this rolls out.
 *
 * Storage keys (in `system_settings`):
 *   fitscan.base_url        - string, defaults to config('services.fitscan.url')
 *   fitscan.admin_api_key   - string, defaults to config('services.fitscan.admin_api_key')
 *   fitscan.tenant_api_key  - string, per-tenant `X-API-Key` for /api/v1/measure
 *                              and other measurement endpoints. Admin endpoints
 *                              use the admin key above instead. Defaults to
 *                              config('services.fitscan.api_key') (FITSCAN_API_KEY).
 */
class FitscanIntegrationSettings
{
    private const SETTING_BASE_URL = 'fitscan.base_url';

    private const SETTING_ADMIN_API_KEY = 'fitscan.admin_api_key';

    private const SETTING_TENANT_API_KEY = 'fitscan.tenant_api_key';

    public function baseUrl(): string
    {
        $stored = SystemSetting::get(self::SETTING_BASE_URL);
        // A stored URL on a host that is no longer allowed is ignored, so
        // a value saved before the allowlist existed can't keep photos
        // flowing to it.
        if (is_string($stored) && $stored !== '' && $this->isAllowedUrl($stored)) {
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
     * Per-tenant Fitscan API key sent as `X-API-Key` on measurement endpoints
     * (e.g. POST /api/v1/measure). Empty string when not configured - callers
     * decide whether to make the request unauthenticated (e.g. local dev with
     * `FITSCAN_REQUIRE_API_KEY=false`) or to surface a configuration error.
     */
    public function tenantApiKey(): string
    {
        $stored = SystemSetting::get(self::SETTING_TENANT_API_KEY);
        if (is_string($stored) && $stored !== '') {
            return $stored;
        }

        return (string) config('services.fitscan.api_key', '');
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
        if (! $this->isAllowedUrl($url)) {
            throw ValidationException::withMessages([
                'url' => ['Fitscan can only run on an allowed host ('.implode(', ', $this->allowedHosts()).').'],
            ]);
        }
        SystemSetting::put(self::SETTING_BASE_URL, $url);
    }

    public function isAllowedUrl(string $url): bool
    {
        $parts = parse_url($url);
        if (! is_array($parts) || ! isset($parts['scheme'], $parts['host'])
            || ! in_array($parts['scheme'], ['http', 'https'], true)) {
            return false;
        }

        return in_array(strtolower($parts['host']), $this->allowedHosts(), true);
    }

    /**
     * @return list<string>
     */
    private function allowedHosts(): array
    {
        return array_values(array_map('strtolower', (array) config('services.fitscan.allowed_hosts', [])));
    }

    public function setAdminApiKey(string $key): void
    {
        SystemSetting::put(self::SETTING_ADMIN_API_KEY, trim($key));
    }

    public function setTenantApiKey(string $key): void
    {
        SystemSetting::put(self::SETTING_TENANT_API_KEY, trim($key));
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
