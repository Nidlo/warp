<?php

declare(strict_types=1);

namespace App\Enums;

enum ExternalPaymentMethod: string
{
    case Cash = 'cash';
    case DirectMomo = 'direct_momo';
    case BankTransfer = 'bank_transfer';
    case Other = 'other';

    public function label(): string
    {
        return match ($this) {
            self::Cash => 'Cash',
            self::DirectMomo => 'Direct MoMo Transfer',
            self::BankTransfer => 'Bank Transfer',
            self::Other => 'Other',
        };
    }
}
