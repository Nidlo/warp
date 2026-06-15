<?php

declare(strict_types=1);

namespace App\Services\Sms;

use App\Concerns\ResolvesRuntimeSettings;

/**
 * Resolves per-provider SMS credentials + sender IDs with "DB first,
 * config fallback" precedence so an admin can rotate a throttled sender
 * ID or a credit-exhausted key from `/admin` without editing `.env` or
 * redeploying. The `.env` values remain the fallback until a row exists
 * in `system_settings`. Secrets (API key, client secret, VAS key) are
 * stored encrypted; sender IDs and the Hubtel client id are not secret.
 *
 * Storage keys live under `sms.<provider>.<field>`.
 */
class SmsProviderSettings
{
    use ResolvesRuntimeSettings;

    public function arkeselSenderId(): string
    {
        return $this->storedSetting('sms.arkesel.sender_id')
            ?? (string) config('services.arkesel.sender_id', 'Nidlo');
    }

    public function arkeselApiKey(): string
    {
        return $this->storedSecret('sms.arkesel.api_key')
            ?? (string) config('services.arkesel.api_key', '');
    }

    public function hubtelSenderId(): string
    {
        return $this->storedSetting('sms.hubtel.sender_id')
            ?? (string) config('services.hubtel.sender_id', 'Nidlo');
    }

    public function hubtelClientId(): string
    {
        return $this->storedSetting('sms.hubtel.client_id')
            ?? (string) config('services.hubtel.client_id', '');
    }

    public function hubtelClientSecret(): string
    {
        return $this->storedSecret('sms.hubtel.client_secret')
            ?? (string) config('services.hubtel.client_secret', '');
    }

    public function moolreSenderId(): string
    {
        return $this->storedSetting('sms.moolre.sender_id')
            ?? (string) config('moolre.sms.sender_id', 'Nidlo');
    }

    public function moolreVaskey(): string
    {
        return $this->storedSecret('sms.moolre.vaskey')
            ?? (string) config('moolre.sms.vaskey', '');
    }

    public function setSenderId(string $provider, string $value): void
    {
        \App\Models\SystemSetting::put("sms.{$provider}.sender_id", trim($value));
    }

    public function setPlain(string $key, string $value): void
    {
        \App\Models\SystemSetting::put($key, trim($value));
    }

    public function setSecret(string $key, string $value): void
    {
        $this->putSecret($key, $value);
    }

    /**
     * @return 'database'|'env'
     */
    public function source(string $key): string
    {
        return $this->sourceFor($key);
    }
}
