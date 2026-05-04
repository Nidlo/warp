<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Enums\PaymentStatus;
use App\Enums\PayoutStatus;
use App\Models\Payout;
use App\Services\Payment\PaymentService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class RefundUnclaimedPayments extends Command
{
    protected $signature = 'payouts:refund-unclaimed
                            {--hours=24 : Hours after which unclaimed payouts are refunded}
                            {--dry-run : Show what would be refunded without actually refunding}';

    protected $description = 'Refund client payments where designer has not added a payout account within the threshold';

    public function __construct(
        private readonly PaymentService $paymentService,
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        $hours = (int) $this->option('hours');
        $dryRun = (bool) $this->option('dry-run');

        $threshold = now()->subHours($hours);

        $payouts = Payout::where('status', PayoutStatus::WalletPending)
            ->where('created_at', '<=', $threshold)
            ->with(['payment', 'designer', 'order'])
            ->get();

        if ($payouts->isEmpty()) {
            $this->info('No unclaimed payouts found older than '.$hours.' hours.');

            return self::SUCCESS;
        }

        $this->info("Found {$payouts->count()} unclaimed payout(s) to refund.");

        $refunded = 0;
        $failed = 0;

        foreach ($payouts as $payout) {
            $payment = $payout->payment;

            if ($payment === null) {
                $this->warn("Payout {$payout->id}: payment not found, skipping.");
                $failed++;

                continue;
            }

            if ($dryRun) {
                $this->line("  [DRY RUN] Would refund payout {$payout->id} (payment {$payment->id}, amount: {$payment->amount} pesewas)");

                continue;
            }

            try {
                // Reverse the ledger: withdraw net from designer's virtual wallet
                $designer = $payout->designer;
                if ($designer !== null && $designer->balanceInt >= $payout->net_amount) {
                    $designer->withdraw($payout->net_amount, [
                        'type' => 'unclaimed_refund',
                        'payout_id' => $payout->id,
                        'reason' => 'designer_no_payout_account_'.$hours.'h',
                    ]);
                } elseif ($designer !== null) {
                    // Force withdraw even if balance is insufficient — the
                    // platform absorbs the difference. This is rare and
                    // financially material, so escalate it: Log::warning
                    // routes to Sentry, the alert payload carries enough
                    // context for finance to reconcile. (BE-NIDLO-PAYOUT-10
                    // / BE-M15)
                    $deficit = $payout->net_amount - max(0, $designer->balanceInt);
                    Log::warning('Platform-absorbed loss on forceWithdraw', [
                        'designer_id' => $designer->id,
                        'payout_id' => $payout->id,
                        'reference' => $payout->reference,
                        'net_amount' => $payout->net_amount,
                        'designer_balance' => $designer->balanceInt,
                        'platform_loss' => $deficit,
                        'reason' => 'designer_no_payout_account_'.$hours.'h',
                    ]);

                    $designer->forceWithdraw($payout->net_amount, [
                        'type' => 'unclaimed_refund',
                        'payout_id' => $payout->id,
                        'reason' => 'designer_no_payout_account_'.$hours.'h',
                        'forced' => true,
                    ]);
                }

                // Initiate refund to client via payment gateway
                $refundedPayment = $this->paymentService->initiateRefund($payment);

                if ($refundedPayment->status === PaymentStatus::Refunded) {
                    $payout->update([
                        'status' => PayoutStatus::Failed,
                        'metadata' => array_merge($payout->metadata ?? [], [
                            'refunded_at' => now()->toISOString(),
                            'refund_reason' => 'unclaimed_'.$hours.'h',
                        ]),
                    ]);

                    $this->info("  Refunded payout {$payout->id} (payment {$payment->id})");
                    $refunded++;
                } else {
                    $this->error("  Failed to refund payment {$payment->id}");
                    $failed++;

                    // Re-deposit to designer's wallet since refund failed
                    if ($designer !== null) {
                        $designer->deposit($payout->net_amount, [
                            'type' => 'refund_reversal',
                            'payout_id' => $payout->id,
                            'reason' => 'gateway_refund_failed',
                        ]);
                    }
                }
            } catch (\Throwable $e) {
                $this->error("  Error processing payout {$payout->id}: {$e->getMessage()}");
                Log::error('RefundUnclaimedPayments: error processing payout', [
                    'payout_id' => $payout->id,
                    'error' => $e->getMessage(),
                ]);
                $failed++;
            }
        }

        $this->newLine();
        if ($dryRun) {
            $this->info("Dry run complete. {$payouts->count()} payout(s) would be refunded.");
        } else {
            $this->info("Refund complete. Refunded: {$refunded}, Failed: {$failed}");
        }

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }
}
