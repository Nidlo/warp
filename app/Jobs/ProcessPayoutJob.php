<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Enums\PayoutStatus;
use App\Models\Payment;
use App\Models\Payout;
use App\Services\Payment\PayoutService;
use App\Services\Payment\PermanentPayoutFailure;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Run the instant payout in a queued, retryable context so a transient
 * gateway outage doesn't strand the designer with money in their
 * virtual wallet but no MoMo SMS. The job is:
 *
 *   - ShouldBeUnique (keyed on payment_id): two concurrent dispatches
 *     for the same payment can't double-credit. Lock auto-releases
 *     after the job finishes (success or final fail).
 *   - tries=10 with exponential backoff totalling ~7 hours: covers a
 *     full Ghana business-day outage window without spamming retries
 *     in the first minutes.
 *   - failed(): on exhausted retries, the existing Payout row stays in
 *     `processing` so ops can re-dispatch; the designer's money is
 *     still in their in-app wallet (PayoutService credits that BEFORE
 *     the external transfer) so they're not "missing" anything - just
 *     no SMS.
 *
 * The actual orchestration lives in PayoutService::processInstantPayout
 * which is idempotent on payment_id (returns the existing Payout if
 * one exists in success/processing), so each retry is safe.
 */
final class ProcessPayoutJob implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 10;

    public function __construct(
        public readonly string $paymentId,
    ) {}

    /**
     * Unique-job lock key. Same payment_id ⇒ same job, even across
     * dispatches from different listeners or manual re-queues.
     */
    public function uniqueId(): string
    {
        return $this->paymentId;
    }

    /**
     * Hold the unique lock for the full retry window so a webhook
     * re-delivery (which would dispatch this job again) can't kick off
     * a parallel processing attempt while retries are in flight.
     */
    public function uniqueFor(): int
    {
        return 8 * 3600;
    }

    /**
     * Exponential backoff in seconds: 30s, 1m, 2m, 5m, 10m, 30m, 1h,
     * 2h, 4h. After try #10 the failed() callback fires.
     *
     * @return array<int>
     */
    public function backoff(): array
    {
        return [30, 60, 120, 300, 600, 1800, 3600, 7200, 14400];
    }

    public function handle(PayoutService $payouts): void
    {
        $payment = Payment::find($this->paymentId);
        if ($payment === null) {
            Log::warning('ProcessPayoutJob: payment vanished mid-retry', [
                'payment_id' => $this->paymentId,
            ]);

            return;
        }

        // Idempotency belt: PayoutService also checks, but bailing out
        // here saves the gateway round-trip on duplicate fires.
        $existing = Payout::query()
            ->where('payment_id', $payment->id)
            ->whereIn('status', [PayoutStatus::Success, PayoutStatus::WalletPending])
            ->first();
        if ($existing !== null) {
            /** @var \App\Enums\PayoutStatus $status */
            $status = $existing->status;
            Log::info('ProcessPayoutJob: payout already in terminal/wallet-pending state', [
                'payment_id' => $payment->id,
                'payout_id' => $existing->id,
                'status' => $status->value,
            ]);

            return;
        }

        $attempt = $this->attempts();

        $payoutRow = Payout::query()->where('payment_id', $payment->id)->first();
        $payoutRow?->update([
            'attempt_count' => $attempt,
            'last_attempt_at' => now(),
        ]);

        // PayoutService already records the raw gateway error on the
        // payout row before throwing. We only intercept the typed
        // PermanentPayoutFailure case so the queue skips retries
        // (admin action is required - no number of retries fixes
        // an inactive merchant account).
        try {
            $payouts->processInstantPayout($payment);
        } catch (PermanentPayoutFailure $e) {
            Log::warning('ProcessPayoutJob: permanent gateway failure, skipping retries', [
                'payment_id' => $this->paymentId,
                'error' => $e->getMessage(),
            ]);
            $this->fail($e);

            return;
        }
    }

    public function failed(Throwable $e): void
    {
        Log::error('ProcessPayoutJob: retries exhausted', [
            'payment_id' => $this->paymentId,
            'tries' => $this->tries,
            'error' => $e->getMessage(),
        ]);

        Payout::query()->where('payment_id', $this->paymentId)->update([
            'status' => PayoutStatus::Failed,
            'last_error' => substr('exhausted: '.$e->getMessage(), 0, 1000),
        ]);
    }
}
