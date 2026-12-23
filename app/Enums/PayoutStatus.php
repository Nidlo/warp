<?php

declare(strict_types=1);

namespace App\Enums;

enum PayoutStatus: string
{
    case Pending = 'pending';
    case Processing = 'processing';
    case Success = 'success';
    case Failed = 'failed';
    case WalletPending = 'wallet_pending';
    /**
     * Admin refunded the underlying payment to the customer instead
     * of trying to deliver the payout (used when the gateway can't
     * complete the transfer and the cycle has to close out).
     */
    case Refunded = 'refunded';

    /**
     * Filament badge colour for this status, from the admin status mapping.
     */
    public function color(): string
    {
        return match ($this) {
            self::Pending => 'gray',
            self::Processing, self::WalletPending => 'info',
            self::Success => 'success',
            self::Failed => 'danger',
            self::Refunded => 'warning',
        };
    }
}
