<?php

declare(strict_types=1);

namespace App\Listeners;

use App\Enums\PaymentStatus;
use App\Events\PaymentStatusChanged;
use App\Jobs\ProcessPayoutJob;

/**
 * Hand the payout off to a queued, retryable job. We used to do the
 * gateway transfer synchronously here, which meant a transient outage
 * silently stranded the designer with money in their virtual wallet
 * but no MoMo SMS. The job handles retries (10 attempts, exponential
 * backoff) and ShouldBeUnique guarding against double-dispatch from a
 * webhook re-delivery.
 */
class ProcessInstantPayout
{
    public function handle(PaymentStatusChanged $event): void
    {
        $payment = $event->payment;

        if ($payment->status !== PaymentStatus::Success) {
            return;
        }

        ProcessPayoutJob::dispatch($payment->id);
    }
}
