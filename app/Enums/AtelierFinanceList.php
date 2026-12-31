<?php

declare(strict_types=1);

namespace App\Enums;

/** The lines of an atelier's finance view, in the order they are shown. */
enum AtelierFinanceList: string
{
    case Payments = 'PAYMENTS';
    case Offline = 'OFFLINE';
    case Refunds = 'REFUNDS';
    case PaidOut = 'PAID_OUT';
    case PayoutsWaiting = 'PAYOUTS_WAITING';
    case Costs = 'COSTS';

    /** The column that places an entry of this list in time. */
    public function dateColumn(): string
    {
        return match ($this) {
            self::Payments, self::Offline => 'paid_at',
            self::Refunds => 'refunded_at',
            self::PaidOut => 'transferred_at',
            self::PayoutsWaiting, self::Costs => 'created_at',
        };
    }
}
