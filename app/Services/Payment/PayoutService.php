<?php

declare(strict_types=1);

namespace App\Services\Payment;

use App\Enums\MomoNetwork;
use App\Enums\PayoutStatus;
use App\Models\Order;
use App\Models\Organization;
use App\Models\Payment;
use App\Models\Payout;
use App\Models\PlatformAccount;
use App\Models\User;
use App\Models\WalletAccount;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class PayoutService
{
    public function __construct(
        private readonly PaymentGatewayManager $gatewayManager,
        private readonly FeeService $feeService,
    ) {}

    /**
     * Process an instant payout after a successful payment.
     *
     * Ledger flow:
     * 1. Deposit gross amount into platform wallet
     * 2. Transfer net amount from platform → payee virtual wallet (fee stays in platform)
     * 3. If the payee has a verified payout account → withdraw from virtual wallet + initiate MoMo transfer
     * 4. If no payout account → wallet_pending status (money stays in virtual wallet)
     *
     * The payee is the atelier for an order placed with an atelier, else
     * the designer. The fee rate is always the designer's.
     */
    public function processInstantPayout(Payment $payment): ?Payout
    {
        if (! config('fees.auto_payout', true)) {
            Log::info('Auto-payout disabled, skipping', ['payment_id' => $payment->id]);

            return null;
        }

        // A webhook and a status poll can report the same payment at once.
        // Only one of them may decide whether a payout exists and send it;
        // the other waits, then finds the payout already there.
        return Cache::lock('payout:payment:'.$payment->id, 120)
            ->block(30, fn (): ?Payout => $this->processInstantPayoutLocked($payment));
    }

    private function processInstantPayoutLocked(Payment $payment): ?Payout
    {

        // Idempotency: skip if a TERMINAL or wallet-holding payout
        // already exists. A previously Failed payout is allowed to
        // re-run (the job's retry loop) - we delete it and start
        // over so the wallet ledger stays clean.
        $existingPayout = Payout::where('payment_id', $payment->id)->first();
        if ($existingPayout !== null) {
            if (in_array($existingPayout->status, [
                PayoutStatus::Pending,
                PayoutStatus::Processing,
                PayoutStatus::Success,
                PayoutStatus::WalletPending,
            ], true)) {
                Log::info('Payout already exists for payment', [
                    'payment_id' => $payment->id,
                    'payout_id' => $existingPayout->id,
                    'status' => $existingPayout->status->value,
                ]);

                return $existingPayout;
            }
            // Failed: ledger was already reversed at fail time; drop
            // the row so the retry below can recreate it cleanly.
            $existingPayout->delete();
        }

        /** @var Order|null $order */
        $order = $payment->order;
        if ($order === null) {
            Log::error('Payout: order not found for payment', ['payment_id' => $payment->id]);

            return null;
        }

        $designer = $order->designer;
        if ($designer === null) {
            Log::error('Payout: designer not found for order', ['order_id' => $order->id]);

            return null;
        }

        $payee = $order->payee();
        if ($payee === null) {
            Log::error('Payout: payee not found for order', ['order_id' => $order->id]);

            return null;
        }

        // Calculate fee
        $feeData = $this->feeService->calculateFee($payment->amount, $designer->id);

        if ($feeData['net'] <= 0) {
            Log::warning('Payout: net amount is zero or negative', [
                'payment_id' => $payment->id,
                'gross' => $payment->amount,
                'fee' => $feeData['fee'],
            ]);

            return null;
        }

        $platform = PlatformAccount::resolve();
        $reference = $this->generatePayoutReference($order->id);

        // Phase A (transactional): commit the wallet ledger writes
        // so the designer's in-app balance reflects the payment even
        // if the external transfer later throws + retries. We make
        // these writes idempotent on payment_id so retried jobs don't
        // double-credit; the wallet library's metadata-search picks
        // up the prior entry on subsequent runs.
        $alreadyCredited = $payee
            ->transactions()
            ->where('meta->payment_id', $payment->id)
            ->where('meta->type', 'designer_payout')
            ->exists();

        if (! $alreadyCredited) {
            DB::transaction(function () use ($payment, $order, $payee, $feeData, $platform) {
                $platform->deposit($payment->amount, [
                    'type' => 'client_payment',
                    'payment_id' => $payment->id,
                    'order_id' => $order->id,
                ]);

                $platform->transfer($payee, $feeData['net'], [
                    'type' => 'designer_payout',
                    'payment_id' => $payment->id,
                    'order_id' => $order->id,
                    'gross_amount' => $payment->amount,
                    'platform_fee' => $feeData['fee'],
                    'fee_rate' => $feeData['rate'],
                ]);
            });
        }

        // Phase B (non-transactional): external transfer. May throw
        // on gateway failure - the job catches + retries. The wallet
        // credit from Phase A persists across retries.
        /** @var WalletAccount|null $walletAccount */
        $walletAccount = $payee->primaryWalletAccount;

        if ($walletAccount !== null) {
            return $this->initiateExternalTransfer(
                payment: $payment,
                payee: $payee,
                order: $order,
                feeData: $feeData,
                reference: $reference,
                phone: $walletAccount->account_number,
                network: $walletAccount->network?->value ?? MomoNetwork::fromPhone($walletAccount->account_number)->value,
                name: $walletAccount->account_name,
            );
        }

        Log::info('Payee has no payout account, marking wallet_pending', [
            'designer_id' => $designer->id,
            'organization_id' => $order->organization_id,
            'order_id' => $order->id,
            'net_amount' => $feeData['net'],
        ]);

        return Payout::create([
            'payment_id' => $payment->id,
            'designer_id' => $designer->id,
            'order_id' => $order->id,
            'gross_amount' => $payment->amount,
            'platform_fee' => $feeData['fee'],
            'fee_rate' => $feeData['rate'],
            'net_amount' => $feeData['net'],
            'provider' => $payment->provider,
            'status' => PayoutStatus::WalletPending,
            'reference' => $reference,
            'metadata' => ['reason' => 'no_payout_account'],
        ]);
    }

    /**
     * Pay out every wallet_pending payout owed to a user or an atelier,
     * once it has a verified payout account. A designer's own payouts
     * never include their ateliers' payouts, and the other way round.
     *
     * @return array<Payout> Processed payouts
     */
    public function processWalletPendingPayouts(User|Organization|int|string $holder): array
    {
        $payee = $holder instanceof Model ? $holder : User::findOrFail($holder);
        $walletAccount = $payee->primaryWalletAccount;

        if ($walletAccount === null) {
            Log::warning('processWalletPendingPayouts: payee still has no wallet account', [
                'payee_id' => $payee->id,
            ]);

            return [];
        }

        $pendingPayouts = Payout::query()
            ->where('status', PayoutStatus::WalletPending)
            ->when(
                $payee instanceof Organization,
                fn (Builder $q) => $q->whereIn('order_id', Order::withTrashed()->where('organization_id', $payee->id)->select('id')),
                fn (Builder $q) => $q->where('designer_id', $payee->id)->personal(),
            )
            ->get();

        $processed = [];

        foreach ($pendingPayouts as $payout) {
            try {
                $processed[] = $this->processWalletPendingPayout(
                    payout: $payout,
                    payee: $payee,
                    walletAccount: $walletAccount,
                );
            } catch (\Throwable $e) {
                Log::error('Failed to process wallet_pending payout', [
                    'payout_id' => $payout->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return $processed;
    }

    /**
     * Mark a payout as successful (from webhook or status check).
     */
    public function markPayoutSuccess(string $reference, array $data = []): ?Payout
    {
        $payout = Payout::where('reference', $reference)->first();

        if ($payout === null) {
            Log::warning('Payout not found for reference', ['reference' => $reference]);

            return null;
        }

        return $this->settleAsPaid($payout, fn (Payout $locked): array => [
            'metadata' => array_merge($locked->metadata ?? [], ['success_data' => $data]),
        ]);
    }

    /**
     * Record a payout an admin paid outside the gateway.
     */
    public function markManuallyPaid(Payout $payout, string $manualReference, string $reason, ?string $actorId): Payout
    {
        return $this->settleAsPaid($payout, fn (Payout $locked): array => [
            'provider_reference' => $manualReference,
            'metadata' => array_merge($locked->metadata ?? [], [
                'manual_override' => true,
                'manual_override_reason' => $reason,
                'manual_override_by' => $actorId,
                'manual_override_at' => now()->toIso8601String(),
            ]),
        ]);
    }

    /**
     * Mark a payout as failed (from webhook or status check).
     * Reverses the virtual wallet withdrawal by depositing back.
     */
    public function markPayoutFailed(string $reference, array $data = []): ?Payout
    {
        $payout = Payout::where('reference', $reference)->first();

        if ($payout === null) {
            Log::warning('Payout not found for reference', ['reference' => $reference]);

            return null;
        }

        return DB::transaction(function () use ($payout, $data): Payout {
            /** @var Payout $locked */
            $locked = Payout::query()->lockForUpdate()->findOrFail($payout->id);

            if ($locked->isFailed()) {
                return $locked;
            }

            // A payout already confirmed as paid is never turned back into
            // a failure automatically: re-crediting the designer would pay
            // them twice if the money did arrive. Ops decide.
            if ($locked->isSuccess()) {
                Log::error('Gateway reported failure for a payout already marked paid', [
                    'payout_id' => $locked->id,
                ]);
                $locked->update([
                    'metadata' => array_merge($locked->metadata ?? [], [
                        'needs_reconciliation' => true,
                        'failure_after_success' => $data,
                    ]),
                ]);

                return $locked->refresh();
            }

            // Only a Processing payout has its amount withdrawn from the
            // payee's wallet; that is the only state with something to give back.
            $payee = $locked->payee();
            if ($locked->status === PayoutStatus::Processing && $payee !== null) {
                $payee->deposit($locked->net_amount, [
                    'type' => 'payout_reversal',
                    'payout_id' => $locked->id,
                    'reason' => 'external_transfer_failed',
                ]);
            }

            $locked->update([
                'status' => PayoutStatus::Failed,
                'metadata' => array_merge($locked->metadata ?? [], [
                    'failure_data' => $data,
                    'needs_reconciliation' => false,
                ]),
            ]);

            return $locked->refresh();
        });
    }

    /**
     * Mark a payout paid, keeping the designer's wallet consistent: a
     * Failed or WalletPending payout has no withdrawal on the ledger (it
     * was reversed, or never made), so one is recorded now. Without this
     * a late success, or an admin marking a reversed payout as paid,
     * would leave the designer both paid and credited.
     *
     * @param  callable(Payout): array<string, mixed>  $attributes
     */
    private function settleAsPaid(Payout $payout, callable $attributes): Payout
    {
        return DB::transaction(function () use ($payout, $attributes): Payout {
            /** @var Payout $locked */
            $locked = Payout::query()->lockForUpdate()->findOrFail($payout->id);

            if ($locked->isSuccess()) {
                return $locked;
            }

            $payee = $locked->payee();
            $notWithdrawn = in_array($locked->status, [PayoutStatus::Failed, PayoutStatus::WalletPending], true);
            if ($notWithdrawn && $payee !== null) {
                // May take the balance below zero if the payee already
                // spent the reversal; the debt then shows on their wallet.
                $payee->forceWithdraw($locked->net_amount, [
                    'type' => 'payout_withdrawal',
                    'payout_id' => $locked->id,
                    'reason' => 'paid_after_reversal',
                ]);
            }

            $changes = $attributes($locked);
            $changes['metadata'] = array_merge(
                $changes['metadata'] ?? ($locked->metadata ?? []),
                ['needs_reconciliation' => false],
            );

            $locked->update([
                'status' => PayoutStatus::Success,
                'transferred_at' => now(),
            ] + $changes);

            return $locked->refresh();
        });
    }

    /**
     * The gateway may have sent the money (timeout, 5xx, duplicate
     * reference). Keep the withdrawal, keep the row Processing, and flag it:
     * a webhook, a status poll or ops settle it. Retrying here could pay the
     * designer twice.
     */
    private function holdForReconciliation(Payout $payout, GatewayResponse $response): Payout
    {
        Log::warning('Payout transfer outcome unknown; holding for reconciliation', [
            'payout_id' => $payout->id,
            'reference' => $payout->reference,
            'provider' => $response->provider->value,
        ]);

        $payout->update([
            'provider' => $response->provider,
            'status' => PayoutStatus::Processing,
            'last_error' => substr($response->message, 0, 1000),
            'metadata' => array_merge($payout->metadata ?? [], [
                'needs_reconciliation' => true,
                'unknown_outcome' => $response->data,
            ]),
        ]);

        return $payout->refresh();
    }

    /**
     * Retry a failed payout.
     */
    public function retryPayout(Payout $payout): Payout
    {
        if (! $payout->isFailed()) {
            return $payout;
        }

        $payee = $payout->payee();
        /** @var WalletAccount|null $walletAccount */
        $walletAccount = $payee?->primaryWalletAccount;

        // Use wallet account details if available, fall back to payout record
        $phone = $walletAccount?->account_number ?? $payout->recipient_phone;
        $network = $walletAccount?->network?->value ?? $payout->recipient_network ?? 'mtn';
        $name = $walletAccount?->account_name ?? $payout->recipient_name ?? 'Nidlo Designer';

        if ($phone === null || $phone === '') {
            Log::error('Retry payout: no phone number available', ['payout_id' => $payout->id]);

            return $payout;
        }

        $newReference = $this->generatePayoutReference($payout->order_id);

        // Withdraw from the payee's virtual wallet for the retry
        try {
            $payee->withdraw($payout->net_amount, [
                'type' => 'payout_withdrawal',
                'payout_id' => $payout->id,
                'retry' => true,
            ]);
        } catch (\Throwable $e) {
            Log::error('Retry payout: insufficient virtual wallet balance', [
                'payout_id' => $payout->id,
                'balance' => $payee?->balanceInt ?? 0,
                'required' => $payout->net_amount,
                'error' => $e->getMessage(),
            ]);

            $payout->update([
                'metadata' => array_merge($payout->metadata ?? [], [
                    'retry_error' => 'Insufficient wallet balance for retry.',
                ]),
            ]);

            return $payout->refresh();
        }

        $payout->update([
            'reference' => $newReference,
            'status' => PayoutStatus::Processing,
            'recipient_phone' => $phone,
            'recipient_network' => $network,
            'recipient_name' => $name,
            'metadata' => array_merge($payout->metadata ?? [], [
                'retried_at' => now()->toISOString(),
                'previous_reference' => $payout->reference,
            ]),
        ]);

        // Use the same gateway the original payment landed in; the
        // payout row carries that provider from creation time.
        $response = $this->gatewayManager->transferFor(
            provider: $payout->provider,
            reference: $newReference,
            amountInPesewas: $payout->net_amount,
            phone: $phone,
            network: $network,
            name: $name,
            description: 'Nidlo payout retry',
        );

        if ($response->success) {
            // Same inline-finalization rule as the initial transfer:
            // if Moolre already confirmed delivery via txstatus=1
            // there's no webhook to wait for.
            $finalStatus = $response->providerStatus === 'success'
                ? PayoutStatus::Success
                : PayoutStatus::Processing;

            $payout->update([
                'provider' => $response->provider,
                'provider_reference' => $response->providerReference,
                'status' => $finalStatus,
                'transferred_at' => $finalStatus === PayoutStatus::Success ? now() : null,
                'metadata' => array_merge($payout->metadata ?? [], [
                    'retry_response' => $response->data,
                ]),
            ]);
        } elseif ($response->outcomeUnknown) {
            return $this->holdForReconciliation($payout, $response);
        } else {
            // Reverse the withdrawal since external transfer failed
            try {
                $payee->deposit($payout->net_amount, [
                    'type' => 'payout_reversal',
                    'payout_id' => $payout->id,
                    'reason' => 'retry_transfer_failed',
                ]);
            } catch (\Throwable $e) {
                Log::error('Failed to reverse wallet withdrawal on retry failure', [
                    'payout_id' => $payout->id,
                    'error' => $e->getMessage(),
                ]);
            }

            $payout->update([
                'provider' => $response->provider,
                'status' => PayoutStatus::Failed,
                'metadata' => array_merge($payout->metadata ?? [], [
                    'retry_error' => $response->message,
                ]),
            ]);
        }

        return $payout->refresh();
    }

    // ── Private helpers ──────────────────────────────────────────

    /**
     * Initiate the external MoMo transfer and create the payout record.
     * Withdraws from the payee's virtual wallet first; reverses on failure.
     */
    private function initiateExternalTransfer(
        Payment $payment,
        User|Organization $payee,
        \App\Models\Order $order,
        array $feeData,
        string $reference,
        string $phone,
        string $network,
        string $name,
    ): Payout {
        // Balance pre-check: bail before withdrawing if our gateway
        // wallet can't cover the transfer + estimated withdrawal fee.
        // null means the balance call itself failed - we proceed
        // anyway since stuck balance-checks must not permanently
        // block real payouts.
        $primary = $this->gatewayManager->primary();
        if ($primary instanceof MoolreService) {
            // Defensive: a balance-check that throws (network blip,
            // Mockery in tests, unexpected API shape) must not break
            // real payouts. Treat any error as "unknown balance" and
            // proceed.
            try {
                $balance = $primary->checkAccountBalance();
            } catch (\Throwable $e) {
                Log::warning('Payout: balance check threw, proceeding without it', [
                    'error' => $e->getMessage(),
                ]);
                $balance = null;
            }
            if ($balance !== null && $balance < $feeData['net']) {
                Log::warning('Payout: insufficient gateway balance, deferring', [
                    'payment_id' => $payment->id,
                    'required' => $feeData['net'],
                    'available' => $balance,
                ]);

                throw new \RuntimeException(
                    "Insufficient gateway balance for payout (need {$feeData['net']}, have {$balance}); will retry."
                );
            }
        }

        // Withdraw from the payee's virtual wallet (money leaving the system)
        $payee->withdraw($feeData['net'], [
            'type' => 'payout_withdrawal',
            'payment_id' => $payment->id,
            'order_id' => $order->id,
        ]);

        // Payouts MUST go through the same gateway that took the
        // deposit - that's where the money is sitting. No silent
        // fallback to a different provider.
        $payoutProvider = $payment->provider;

        $payout = Payout::create([
            'payment_id' => $payment->id,
            'designer_id' => $order->designer_id,
            'order_id' => $order->id,
            'gross_amount' => $payment->amount,
            'platform_fee' => $feeData['fee'],
            'fee_rate' => $feeData['rate'],
            'net_amount' => $feeData['net'],
            'provider' => $payoutProvider,
            'status' => PayoutStatus::Processing,
            'reference' => $reference,
            'recipient_phone' => $phone,
            'recipient_network' => $network,
            'recipient_name' => $name,
        ]);

        // Initiate the external transfer on the SAME gateway that
        // received the deposit - no fallback.
        $response = $this->gatewayManager->transferFor(
            provider: $payoutProvider,
            reference: $reference,
            amountInPesewas: $feeData['net'],
            phone: $phone,
            network: $network,
            name: $name,
            description: 'Nidlo payout for order',
        );

        if ($response->success) {
            // If Moolre's response already confirmed delivery
            // (data.txstatus=1) the gateway has nothing more to tell
            // us via webhook - finalize inline. Otherwise leave the
            // row Processing so a later webhook / status poll can
            // promote it.
            $finalStatus = $response->providerStatus === 'success'
                ? PayoutStatus::Success
                : PayoutStatus::Processing;

            $payout->update([
                'provider' => $response->provider,
                'provider_reference' => $response->providerReference,
                'status' => $finalStatus,
                'transferred_at' => $finalStatus === PayoutStatus::Success ? now() : null,
                'metadata' => ['transfer_response' => $response->data],
            ]);

            return $payout->refresh();
        }

        if ($response->outcomeUnknown) {
            return $this->holdForReconciliation($payout, $response);
        }

        // Transfer failed. Reverse the wallet withdrawal so the
        // designer's in-app balance reflects reality, mark the row
        // failed for ops visibility, and THROW so the queued retry
        // loop in ProcessPayoutJob picks it up. Throwing is what
        // distinguishes the new flow from the old "swallow + log"
        // synchronous listener.
        Log::warning('Payout transfer failed (will retry via job)', [
            'payout_id' => $payout->id,
            'reference' => $reference,
            'provider' => $response->provider->value,
            'error' => $response->message,
        ]);

        try {
            $payee->deposit($feeData['net'], [
                'type' => 'payout_reversal',
                'payout_id' => $payout->id,
                'reason' => 'transfer_failed',
            ]);
        } catch (\Throwable $e) {
            Log::error('Failed to reverse wallet withdrawal', [
                'payout_id' => $payout->id,
                'error' => $e->getMessage(),
            ]);
        }

        $isPermanent = PayoutErrorClassifier::isPermanent($response);

        $payout->update([
            'provider' => $response->provider,
            'status' => PayoutStatus::Failed,
            'last_error' => substr($response->message, 0, 1000),
            'metadata' => [
                'transfer_error' => $response->message,
                'transfer_data' => $response->data,
                'is_permanent_failure' => $isPermanent,
            ],
        ]);

        if ($isPermanent) {
            // Skip the retry queue entirely - no amount of automated
            // retries will recover from a permanent gateway error
            // (account inactive, API not enabled, invalid recipient).
            // Admin must fix the upstream OR refund the customer.
            throw new PermanentPayoutFailure("Permanent gateway failure: {$response->message}");
        }

        throw new \RuntimeException("Gateway transfer failed: {$response->message}");
    }

    /**
     * Process a single wallet_pending payout.
     */
    private function processWalletPendingPayout(
        Payout $payout,
        User|Organization $payee,
        \App\Models\WalletAccount $walletAccount,
    ): Payout {
        $newReference = $this->generatePayoutReference($payout->order_id);

        // Withdraw from the payee's virtual wallet
        $payee->withdraw($payout->net_amount, [
            'type' => 'payout_withdrawal',
            'payout_id' => $payout->id,
            'triggered_by' => 'wallet_account_added',
        ]);

        $network = $walletAccount->network?->value ?? MomoNetwork::fromPhone($walletAccount->account_number)->value;

        $payout->update([
            'reference' => $newReference,
            'status' => PayoutStatus::Processing,
            'recipient_phone' => $walletAccount->account_number,
            'recipient_network' => $network,
            'recipient_name' => $walletAccount->account_name,
            'metadata' => array_merge($payout->metadata ?? [], [
                'wallet_account_id' => $walletAccount->id,
                'processed_at' => now()->toISOString(),
            ]),
        ]);

        // Same-gateway rule: the original payment landed in this
        // provider's wallet, so the transfer must come from that
        // provider too.
        $response = $this->gatewayManager->transferFor(
            provider: $payout->provider,
            reference: $newReference,
            amountInPesewas: $payout->net_amount,
            phone: $walletAccount->account_number,
            network: $network,
            name: $walletAccount->account_name,
            description: 'Nidlo payout (wallet account added)',
        );

        if ($response->success) {
            $payout->update([
                'provider' => $response->provider,
                'provider_reference' => $response->providerReference,
                'metadata' => array_merge($payout->metadata ?? [], [
                    'transfer_response' => $response->data,
                ]),
            ]);
        } elseif ($response->outcomeUnknown) {
            return $this->holdForReconciliation($payout, $response);
        } else {
            // Reverse the withdrawal
            try {
                $payee->deposit($payout->net_amount, [
                    'type' => 'payout_reversal',
                    'payout_id' => $payout->id,
                    'reason' => 'wallet_pending_transfer_failed',
                ]);
            } catch (\Throwable $e) {
                Log::error('Failed to reverse wallet withdrawal for pending payout', [
                    'payout_id' => $payout->id,
                    'error' => $e->getMessage(),
                ]);
            }

            $payout->update([
                'provider' => $response->provider,
                'status' => PayoutStatus::Failed,
                'metadata' => array_merge($payout->metadata ?? [], [
                    'transfer_error' => $response->message,
                ]),
            ]);
        }

        return $payout->refresh();
    }

    private function generatePayoutReference(string $orderId): string
    {
        // Random suffix: second-resolution timestamps collided when two
        // payouts for the same order were created in the same second.
        return 'PAYOUT-'.substr($orderId, 0, 8).'-'.Str::lower(Str::ulid()->toBase32());
    }
}
