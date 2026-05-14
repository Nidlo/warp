<?php

declare(strict_types=1);

namespace App\Events;

use App\Models\Measurement;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * Fires after `MeasurementService::createForPendingClient` commits a new
 * walk-in (orphan) measurement. The auto-invite-SMS listener picks this
 * up and texts the parked phone a claim link, phone-level deduped.
 *
 * Separate from `MeasurementScanCompleted` because that event is about
 * the AI scan job lifecycle (and broadcasts to a private channel); this
 * one is a server-side trigger for outreach with no client subscription.
 */
class PendingMeasurementCreated
{
    use Dispatchable, SerializesModels;

    public function __construct(
        public readonly Measurement $measurement,
    ) {}
}
