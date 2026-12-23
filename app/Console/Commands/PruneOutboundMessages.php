<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\DeliveryLog;
use App\Models\OutboundMessage;
use App\Services\Messaging\MessagingRetentionSettings;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Deletes outbound-message and delivery log rows older than the configured
 * retention window (admin override, else config default, minimum 1 day). Hard delete
 * by design: these rows are operational telemetry, not user records, and
 * the retention window is itself the privacy control over the encrypted
 * message bodies. Chunked so a large backlog can't blow up in one query.
 */
class PruneOutboundMessages extends Command
{
    protected $signature = 'messaging:prune';

    protected $description = 'Delete outbound-message and delivery logs older than the configured retention window';

    public function handle(MessagingRetentionSettings $retention): int
    {
        $days = $retention->days();
        $cutoff = now()->subDays($days);
        $deleted = 0;

        do {
            $batch = OutboundMessage::query()
                ->where('created_at', '<', $cutoff)
                ->limit(1000)
                ->delete();

            $deleted += $batch;
        } while ($batch > 0);

        $deliveries = 0;

        do {
            $batch = DeliveryLog::query()
                ->where('created_at', '<', $cutoff)
                ->limit(1000)
                ->delete();

            $deliveries += $batch;
        } while ($batch > 0);

        Log::info('messaging:prune completed', ['retention_days' => $days, 'deleted' => $deleted, 'deliveries_deleted' => $deliveries]);
        $this->info("Pruned {$deleted} outbound message(s) and {$deliveries} delivery log(s) older than {$days} day(s).");

        return self::SUCCESS;
    }
}
