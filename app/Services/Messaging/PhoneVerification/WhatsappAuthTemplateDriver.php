<?php

declare(strict_types=1);

namespace App\Services\Messaging\PhoneVerification;

use App\Services\Whatsapp\WhatsappClient;
use App\Services\Whatsapp\WhatsappException;

final class WhatsappAuthTemplateDriver implements VerificationDriver
{
    public function __construct(private readonly WhatsappClient $client) {}

    public function key(): string
    {
        return 'whatsapp_auth_template';
    }

    public function isAvailable(): bool
    {
        return $this->client->isConfigured()
            && filled(config('messaging.whatsapp.templates.verification_code.name'));
    }

    public function send(string $e164, string $code): bool
    {
        try {
            $this->client->sendAuthenticationCode($e164, $code);

            return true;
        } catch (WhatsappException) {
            return false;
        }
    }
}
