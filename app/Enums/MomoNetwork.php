<?php

declare(strict_types=1);

namespace App\Enums;

enum MomoNetwork: string
{
    case Mtn = 'mtn';
    case Telecel = 'telecel';
    case At = 'at';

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
