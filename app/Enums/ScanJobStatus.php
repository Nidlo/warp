<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Lifecycle states for a single AI body-scan attempt
 * (`measurement_scan_jobs.status`). Each state implies a different
 * frontend treatment: queued/running keep the pending banner, completed
 * routes the user into the review step, failed/image_rejected re-open the
 * upload step with the persisted images pre-loaded.
 */
enum ScanJobStatus: string
{
    case Queued = 'queued';
    case Running = 'running';
    case Completed = 'completed';
    case Failed = 'failed';
    case ImageRejected = 'image_rejected';

    /** True when the job has reached a terminal state. */
    public function isTerminal(): bool
    {
        return match ($this) {
            self::Completed, self::Failed, self::ImageRejected => true,
            self::Queued, self::Running => false,
        };
    }
}
