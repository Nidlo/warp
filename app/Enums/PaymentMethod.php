<?php

declare(strict_types=1);

namespace App\Enums;

enum PaymentMethod: string
{
    case Card = 'card';
    case MomoMtn = 'momo_mtn';
    case MomoVodafone = 'momo_vodafone';
    case MomoAirteltigo = 'momo_airteltigo';

    public function isMomo(): bool
    {
        return match ($this) {
            self::MomoMtn, self::MomoVodafone, self::MomoAirteltigo => true,
            default => false,
        };
    }

    public function paystackChannel(): string
    {
        return match ($this) {
            self::Card => 'card',
            default => 'mobile_money',
        };
    }

    public function paystackProvider(): ?string
    {
        return match ($this) {
            self::MomoMtn => 'mtn',
            self::MomoVodafone => 'vodafone',
            self::MomoAirteltigo => 'airteltigo',
            default => null,
        };
    }

    /**
     * Get the Moolre channel code for this payment method.
     * Channel codes are configurable in config/moolre.php.
     */
    public function moolreChannel(): ?string
    {
        if (! $this->isMomo()) {
            return null;
        }

        return (string) config("moolre.channels.{$this->value}", '13');
    }
}
