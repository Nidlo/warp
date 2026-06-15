<?php

declare(strict_types=1);

namespace App\Services\Notification;

use App\Concerns\ResolvesRuntimeSettings;
use App\Models\SystemSetting;

/**
 * Resolves the email (Resend) credentials + from-identity with "DB first,
 * config fallback" precedence, mirroring SmsProviderSettings. Lets an
 * admin rotate the Resend API key or change the from-name/address from
 * `/admin` without touching `.env`. The API key is stored encrypted; the
 * from-address/name are not secret.
 *
 * Storage keys: `mail.resend.api_key`, `mail.from_address`, `mail.from_name`.
 */
class MailProviderSettings
{
    use ResolvesRuntimeSettings;

    public function apiKey(): string
    {
        return $this->storedSecret('mail.resend.api_key')
            ?? (string) config('services.resend.key', '');
    }

    public function fromAddress(): string
    {
        return $this->storedSetting('mail.from_address')
            ?? (string) config('services.resend.from_address', 'noreply@nidlo.test');
    }

    public function fromName(): string
    {
        return $this->storedSetting('mail.from_name')
            ?? (string) config('services.resend.from_name', 'Nidlo');
    }

    public function setApiKey(string $value): void
    {
        $this->putSecret('mail.resend.api_key', $value);
    }

    public function setFromAddress(string $value): void
    {
        SystemSetting::put('mail.from_address', trim($value));
    }

    public function setFromName(string $value): void
    {
        SystemSetting::put('mail.from_name', trim($value));
    }

    /**
     * @return 'database'|'env'
     */
    public function source(string $key): string
    {
        return $this->sourceFor($key);
    }
}
