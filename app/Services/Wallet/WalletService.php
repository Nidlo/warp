<?php

declare(strict_types=1);

namespace App\Services\Wallet;

use App\Enums\MomoNetwork;
use App\Enums\WalletType;
use App\Models\Organization;
use App\Models\User;
use App\Models\WalletAccount;
use App\Services\Payment\MoolreService;
use App\Services\Payment\PayoutService;
use App\Services\Payment\PaystackService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redis;
use Illuminate\Validation\ValidationException;

class WalletService
{
    public function __construct(
        private readonly MoolreService $moolre,
        private readonly PaystackService $paystack,
        private readonly PayoutService $payoutService,
    ) {}

    /**
     * Resolve a MoMo account name via the gateway chain: Moolre primary,
     * Paystack fallback. The verified name from whichever gateway
     * responds becomes the authoritative holder name on the wallet
     * account. The client-supplied name is never trusted (audit BE-C3):
     * a fabricated name would route the next instant payout (~90% of
     * the order deposit) to an attacker-controlled phone.
     *
     * Moolre is primary because it is the gateway that actually
     * disburses payouts; matching its name catalogue avoids the
     * Paystack-says-X / Moolre-knows-Y disagreement that produces
     * "name mismatch" transfer rejections at payout time.
     *
     * @return array{account_name: string, account_number: string, source: string}
     *
     * @throws ValidationException
     */
    public function resolveMomoAccount(string $phone, MomoNetwork $network): array
    {
        $moolreResponse = $this->moolre->validateAccount($phone, $network->value);
        if ($moolreResponse->success) {
            return [
                'account_name' => (string) ($moolreResponse->data['account_name'] ?? ''),
                'account_number' => (string) ($moolreResponse->data['account_number'] ?? $phone),
                'source' => 'moolre',
            ];
        }

        Log::warning('Wallet resolve: Moolre validate failed, trying Paystack', [
            'network' => $network->value,
            'moolre_message' => $moolreResponse->message,
        ]);

        $paystackResponse = $this->paystack->resolveAccount(
            accountNumber: $phone,
            bankCode: $network->paystackBankCode(),
        );

        if ($paystackResponse->success) {
            return [
                'account_name' => (string) ($paystackResponse->data['account_name'] ?? ''),
                'account_number' => (string) ($paystackResponse->data['account_number'] ?? $phone),
                'source' => 'paystack',
            ];
        }

        Log::warning('Wallet resolve: both gateways failed', [
            'network' => $network->value,
            'moolre_message' => $moolreResponse->message,
            'paystack_message' => $paystackResponse->message,
        ]);

        throw ValidationException::withMessages([
            'phone' => "Couldn't verify this phone number with either provider. Please double-check the number and network and try again.",
        ]);
    }

    /**
     * Add a new wallet account (MoMo payout destination) for a user or an atelier.
     * Does NOT verify - call verifyWallet() separately after designer confirmation.
     *
     * The supplied $accountName is IGNORED. The authoritative holder name
     * comes from Paystack's Bank Resolve API; relying on the client value
     * would let a designer point payouts at any phone with a fabricated
     * holder name, draining funds on the next instant payout.
     */
    public function addWallet(
        User|Organization $holder,
        WalletType $type,
        string $accountNumber,
        string $accountName,
        MomoNetwork $network,
    ): WalletAccount {
        // Check for duplicate
        $exists = $holder->walletAccounts()
            ->where('account_number', $accountNumber)
            ->where('type', $type)
            ->exists();

        if ($exists) {
            throw ValidationException::withMessages([
                'account_number' => 'This account has already been added.',
            ]);
        }

        $resolved = $this->resolveMomoAccount($accountNumber, $network);

        return $holder->walletAccounts()->create([
            'type' => $type,
            'account_number' => $resolved['account_number'],
            'account_name' => $resolved['account_name'],
            'bank_code' => $network->paystackBankCode(),
            'network' => $network,
            'is_primary' => false,
            'is_verified' => false,
        ]);
    }

    /**
     * Mark a wallet account as verified (designer confirmed the resolved name).
     * If the user has no other primary wallet, this becomes primary.
     */
    public function verifyWallet(WalletAccount $wallet): WalletAccount
    {
        $wallet = DB::transaction(function () use ($wallet): WalletAccount {
            $wallet->update([
                'is_verified' => true,
                'verified_at' => now(),
            ]);

            // Auto-set as primary if user has no verified primary
            $hasPrimary = $wallet->holder()->walletAccounts()
                ->where('id', '!=', $wallet->id)
                ->where('is_primary', true)
                ->where('is_verified', true)
                ->exists();

            if (! $hasPrimary) {
                $wallet->update(['is_primary' => true]);
            }

            return $wallet->refresh();
        });

        // Pay out any wallet_pending payouts now the designer has a verified
        // account. Done after the commit so no gateway transfer runs while
        // the transaction holds its locks.
        $this->triggerPendingPayouts($wallet->holder());

        return $wallet;
    }

    /**
     * Add and immediately verify a wallet account.
     * Used when designer confirms the resolved account name in a single step.
     */
    public function addAndVerifyWallet(
        User|Organization $holder,
        WalletType $type,
        string $accountNumber,
        string $accountName,
        MomoNetwork $network,
    ): WalletAccount {
        $wallet = $this->addWallet($holder, $type, $accountNumber, $accountName, $network);

        return $this->verifyWallet($wallet);
    }

    /**
     * Set a wallet account as the user's primary payout destination.
     * Must be verified.
     *
     * QA-BE-WALLET-006 - Rate-limited to one rotation every 24h per user
     * via a Redis SETEX key. A compromised account could otherwise flip
     * the primary wallet repeatedly to siphon a payout that's already
     * in flight. The first call after the cooldown window is allowed;
     * subsequent calls within 24h fail with the remaining seconds in
     * the validation message so the FE can surface "try again in X
     * hours" without a separate query.
     */
    public function setPrimary(WalletAccount $wallet): WalletAccount
    {
        if (! $wallet->is_verified) {
            throw ValidationException::withMessages([
                'wallet' => 'Only verified wallets can be set as primary.',
            ]);
        }

        $holderId = $wallet->user_id ?? $wallet->organization_id;
        $cooldownKey = "wallet:set_primary_cooldown:{$holderId}";
        $cooldownSeconds = 24 * 60 * 60;

        $remainingTtl = (int) Redis::ttl($cooldownKey);
        if ($remainingTtl > 0) {
            $hours = (int) ceil($remainingTtl / 3600);
            throw ValidationException::withMessages([
                'wallet' => "Primary wallet was rotated recently. Try again in roughly {$hours} hour(s).",
            ]);
        }

        return DB::transaction(function () use ($wallet, $cooldownKey, $cooldownSeconds): WalletAccount {
            // Unset current primary
            $wallet->holder()->walletAccounts()
                ->where('id', '!=', $wallet->id)
                ->where('is_primary', true)
                ->update(['is_primary' => false]);

            $wallet->update(['is_primary' => true]);
            $wallet->refresh();

            // Stamp the cooldown AFTER the DB transaction commits-in-spirit
            // (still inside the closure, but Redis is outside the SQL tx;
            // worst case we rotate and then the SQL tx rolls back, leaving
            // a 24h block on a no-op flip - acceptable for the threat model).
            Redis::setex($cooldownKey, $cooldownSeconds, '1');

            return $wallet;
        });
    }

    /**
     * Remove a wallet account.
     * Cannot remove if it's the only verified wallet and there are pending payouts.
     */
    public function removeWallet(WalletAccount $wallet): void
    {
        // Check if this is the only verified wallet
        $holder = $wallet->holder();
        $verifiedCount = $holder->walletAccounts()
            ->where('is_verified', true)
            ->count();

        if ($verifiedCount <= 1 && $wallet->is_verified) {
            // Check for pending/wallet_pending payouts
            $orders = $holder instanceof Organization ? $holder->orders() : $holder->designerOrders()->whereNull('organization_id');
            $hasPendingPayouts = $orders
                ->whereHas('payouts', fn ($q) => $q->whereIn('status', ['pending', 'processing', 'wallet_pending']))
                ->exists();

            if ($hasPendingPayouts) {
                throw ValidationException::withMessages([
                    'wallet' => 'Cannot remove your only verified wallet while you have pending payouts.',
                ]);
            }
        }

        $wasPrimary = $wallet->is_primary;

        $wallet->delete();

        // If deleted wallet was primary, promote another verified wallet
        if ($wasPrimary) {
            $nextWallet = $holder->walletAccounts()
                ->where('is_verified', true)
                ->first();

            if ($nextWallet) {
                $nextWallet->update(['is_primary' => true]);
            }
        }

        Log::info('Wallet account removed', [
            'user_id' => $wallet->user_id,
            'organization_id' => $wallet->organization_id,
            'wallet_type' => $wallet->type->value,
            'account_number' => $wallet->account_number,
        ]);
    }

    /**
     * Trigger processing of any wallet_pending payouts for this user or atelier.
     */
    private function triggerPendingPayouts(User|Organization $holder): void
    {
        try {
            $this->payoutService->processWalletPendingPayouts($holder);
        } catch (\Throwable $e) {
            Log::error('Failed to process wallet_pending payouts after verification', [
                'payee_id' => $holder->id,
                'error' => $e->getMessage(),
            ]);
        }
    }
}
