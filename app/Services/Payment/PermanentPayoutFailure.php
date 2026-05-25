<?php

declare(strict_types=1);

namespace App\Services\Payment;

use RuntimeException;

/**
 * Thrown by PayoutService when the gateway response signals a
 * permanent failure (account inactive, API not enabled, invalid
 * recipient). ProcessPayoutJob catches this specifically and calls
 * $this->fail() to skip the retry queue - automated retries
 * cannot recover from these errors, only admin intervention can.
 */
final class PermanentPayoutFailure extends RuntimeException {}
