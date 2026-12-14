<?php

declare(strict_types=1);

namespace App\Services\Messaging\PhoneVerification;

use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Delivers a phone verification code through the first driver, in
 * `messaging.verification_drivers` order, that is configured and succeeds.
 */
final class VerificationCodeSender
{
    /** @var array<string, VerificationDriver> */
    private array $drivers = [];

    public function __construct(
        WhatsappAuthTemplateDriver $whatsapp,
        TelegramGatewayDriver $telegram,
        SmsDriver $sms,
    ) {
        foreach ([$whatsapp, $telegram, $sms] as $driver) {
            $this->drivers[$driver->key()] = $driver;
        }
    }

    public function send(string $e164, string $code): bool
    {
        foreach ((array) config('messaging.verification_drivers', []) as $key) {
            $driver = $this->drivers[$key] ?? null;
            if ($driver === null || ! $driver->isAvailable()) {
                continue;
            }

            try {
                $sent = $driver->send($e164, $code);
            } catch (Throwable $e) {
                report($e);
                $sent = false;
            }

            Log::info('phone code delivery', ['driver' => $key, 'sent' => $sent]);

            if ($sent) {
                return true;
            }
        }

        return false;
    }
}
