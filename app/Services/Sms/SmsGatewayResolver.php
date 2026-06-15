<?php

declare(strict_types=1);

namespace App\Services\Sms;

use InvalidArgumentException;

/**
 * Build a concrete SmsGateway for a name. The admin Settings page
 * persists `"arkesel" | "hubtel" | "moolre" | "none"` to
 * SystemSetting and SmsServiceProvider passes that string in here.
 * Credentials + sender IDs come from SmsProviderSettings (DB override
 * first, .env fallback), so a rotated key/sender ID takes effect on the
 * next resolve without a redeploy. Unknown names throw so an out-of-band
 * misconfiguration fails loudly instead of silently never sending.
 */
class SmsGatewayResolver
{
    public const SUPPORTED = ['arkesel', 'hubtel', 'moolre', 'none'];

    public function __construct(
        private readonly SmsProviderSettings $settings,
    ) {}

    public function resolve(string $name): SmsGateway
    {
        return match ($name) {
            'arkesel' => new ArkeselSmsGateway(
                apiKey: $this->settings->arkeselApiKey(),
                senderId: $this->settings->arkeselSenderId(),
            ),
            'hubtel' => new HubtelSmsGateway(
                clientId: $this->settings->hubtelClientId(),
                clientSecret: $this->settings->hubtelClientSecret(),
                senderId: $this->settings->hubtelSenderId(),
            ),
            'moolre' => new MoolreSmsGateway(
                vaskey: $this->settings->moolreVaskey(),
                senderId: $this->settings->moolreSenderId(),
                baseUrl: (string) config('moolre.base_url'),
            ),
            'none' => new NullSmsGateway,
            default => throw new InvalidArgumentException("Unknown SMS gateway: {$name}"),
        };
    }
}
