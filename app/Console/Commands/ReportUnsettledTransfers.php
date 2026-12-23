<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Enums\PayoutStatus;
use App\Models\Payment;
use App\Models\Payout;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Raises payouts and refunds whose transfer outcome is still unknown after
 * the threshold. The gateway callback normally settles them; when it never
 * arrives, finance confirms in the gateway dashboard and settles the row
 * from the admin panel. Logged at warning level so it reaches alerting.
 */
class ReportUnsettledTransfers extends Command
{
    protected $signature = 'payments:report-unsettled {--hours=2 : Age after which an unsettled transfer is reported}';

    protected $description = 'Alert on payouts and refunds whose transfer outcome is still unknown';

    public function handle(): int
    {
        $threshold = now()->subHours((int) $this->option('hours'));

        $payouts = Payout::query()
            ->where('status', PayoutStatus::Processing)
            ->where('updated_at', '<=', $threshold)
            ->get(['id', 'reference', 'net_amount', 'updated_at']);

        $refunds = Payment::query()
            ->where('metadata->refund_attempt->status', 'processing')
            ->where('updated_at', '<=', $threshold)
            ->get(['id', 'reference', 'metadata', 'updated_at']);

        foreach ($payouts as $payout) {
            Log::warning('Payout transfer still unsettled', [
                'payout_id' => $payout->id,
                'reference' => $payout->reference,
                'net_amount' => $payout->net_amount,
                'since' => $payout->updated_at?->toIso8601String(),
            ]);
        }

        foreach ($refunds as $payment) {
            Log::warning('Refund transfer still unsettled', [
                'payment_id' => $payment->id,
                'refund_reference' => $payment->refundAttempt()['reference'] ?? null,
                'since' => $payment->updated_at?->toIso8601String(),
            ]);
        }

        $this->info("Unsettled: {$payouts->count()} payout(s), {$refunds->count()} refund(s).");

        return self::SUCCESS;
    }
}
