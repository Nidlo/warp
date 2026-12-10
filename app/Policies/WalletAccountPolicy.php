<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\User;
use App\Models\WalletAccount;

/**
 * Admin-side access to designer wallet accounts. Designers manage their own
 * wallets via the PWA - admin only views and re-resolves names against the
 * gateway (audit BE-C3 closure).
 */
class WalletAccountPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->can('payout.view');
    }

    public function view(User $user, WalletAccount $wallet): bool
    {
        return $user->can('payout.view');
    }

    public function reresolve(User $user, WalletAccount $wallet): bool
    {
        return $user->can('payout.retry');
    }

    public function update(User $user, WalletAccount $wallet): bool
    {
        return $user->can('payout.retry');
    }

    public function create(User $user): bool
    {
        return false;
    }

    public function delete(User $user, WalletAccount $wallet): bool
    {
        return false;
    }

    public function forceDelete(User $user, WalletAccount $wallet): bool
    {
        return false;
    }
}
