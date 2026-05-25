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
}
