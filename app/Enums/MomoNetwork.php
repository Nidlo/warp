<?php

declare(strict_types=1);

namespace App\Enums;

enum MomoNetwork: string
{
    case Mtn = 'mtn';
    case Telecel = 'telecel';
    case At = 'at';

    /**
     * Network from a Ghana MoMo number's prefix. Unknown prefixes fall back
     * to MTN, the largest network.
     */
    public static function fromPhone(string $phone): self
    {
        $local = $phone;
        if (str_starts_with($phone, '+233')) {
            $local = '0'.substr($phone, 4);
        } elseif (str_starts_with($phone, '233')) {
            $local = '0'.substr($phone, 3);
        }

        return match (substr($local, 0, 3)) {
            '020', '050' => self::Telecel,
            '026', '056', '027', '057' => self::At,
            default => self::Mtn,
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::Mtn => 'MTN Mobile Money',
            self::Telecel => 'Telecel Cash',
            self::At => 'AT Money',
        };
    }

    public function paystackBankCode(): string
    {
        return match ($this) {
            self::Mtn => 'MTN',
            self::Telecel => 'VOD',
            self::At => 'ATL',
        };
    }
}
