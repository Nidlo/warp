<?php

declare(strict_types=1);

namespace App\Services\Sms;

use InvalidArgumentException;

/**
 * Build a concrete SmsGateway for a name. The admin Settings page
 * persists `"arkesel" | "hubtel" | "moolre" | "none"` to
 * SystemSetting and SmsServiceProvider passes that string in here.
 * Unknown names throw so an out-of-band misconfiguration fails loudly
 * instead of silently never sending.
 */
class SmsGatewayResolver
{
    public const SUPPORTED = ['arkesel', 'hubtel', 'moolre', 'none'];

    public function resolve(string $name): SmsGateway
    {
        return match ($name) {
            'arkesel' => new ArkeselSmsGateway(
                apiKey: (string) config('services.arkesel.api_key'),
                senderId: (string) config('services.arkesel.sender_id'),
            ),
            'hubtel' => new HubtelSmsGateway(
                clientId: (string) config('services.hubtel.client_id'),
                clientSecret: (string) config('services.hubtel.client_secret'),
                senderId: (string) config('services.hubtel.sender_id'),
            ),
            'moolre' => new MoolreSmsGateway(
                vaskey: (string) config('moolre.sms.vaskey'),
                senderId: (string) config('moolre.sms.sender_id'),
                baseUrl: (string) config('moolre.base_url'),
            ),
            'none' => new NullSmsGateway,
            default => throw new InvalidArgumentException("Unknown SMS gateway: {$name}"),
        };
    }
}
