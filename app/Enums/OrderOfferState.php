<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Where an offer on an order stands. Only an open one can be answered, and
 * an order has at most one open at a time.
 */
enum OrderOfferState: string
{
    case Open = 'open';
    case Accepted = 'accepted';
    case Declined = 'declined';
    /** The other side answered with an offer of their own. */
    case Countered = 'countered';
    /** Never answered: its author sent a newer one, the price was agreed another way, or the order ended. */
    case Closed = 'closed';
}
