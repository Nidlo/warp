<?php

declare(strict_types=1);

namespace App\Events;

use App\Models\MeasurementScanJob;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * Fires when a scan job reaches a terminal state - completed, failed, or
 * image_rejected. The FE subscribes to the user's private channel to
 * react without polling.
 *
 * Sprint 33a (this commit): event exists but doesn't broadcast - the FE
 * polls via the `measurementScanJob(id)` query. Sprint 33b will add
 * `implements ShouldBroadcast` and wire Reverb so the FE can swap polling
 * for subscription.
 */
class MeasurementScanCompleted
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public function __construct(
        public readonly MeasurementScanJob $job,
    ) {}

    /**
     * Sprint 33b will add `implements ShouldBroadcast` to the class and
     * lean on this method. Defined now so the wiring is one diff away.
     *
     * @return array<int, PrivateChannel>
     */
    public function broadcastOn(): array
    {
        return [
            new PrivateChannel("measurement-scans.{$this->job->user_id}"),
        ];
    }

    public function broadcastAs(): string
    {
        return 'scan.completed';
    }

    /**
     * Payload shape the FE consumes - kept stable across status values so
     * a single handler covers completed/failed/image_rejected.
     *
     * @return array<string, mixed>
     */
    public function broadcastWith(): array
    {
        return [
            'jobId' => $this->job->id,
            'status' => $this->job->status->value,
            'errorCategory' => $this->job->error_category?->value,
            'errorMessage' => $this->job->error_message,
        ];
    }
}
