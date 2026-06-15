<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Delivery state of an outbound message. `Sent` means the provider
 * accepted it; `Delivered`/`Undelivered` come from a later provider
 * status check; `Unknown` is the honest default when a provider exposes
 * no delivery-report API for the stored message id.
 */
enum MessageStatus: string
{
    case Sent = 'sent';
    case Failed = 'failed';
    case Delivered = 'delivered';
    case Undelivered = 'undelivered';
    case Unknown = 'unknown';

    public function label(): string
    {
        return ucfirst($this->value);
    }

    public function color(): string
    {
        return match ($this) {
            self::Sent => 'info',
            self::Delivered => 'success',
            self::Failed, self::Undelivered => 'danger',
            self::Unknown => 'gray',
        };
    }
}
