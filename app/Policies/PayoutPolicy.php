<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\Payout;
use App\Models\User;

/**
 * Gates Filament admin access to designer payouts via Spatie permissions.
 * super-admin gets blanket access via `Gate::before` in AppServiceProvider.
 */
class PayoutPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->can('payout.view');
    }

    public function view(User $user, Payout $payout): bool
    {
        return $user->can('payout.view');
    }

    public function retry(User $user, Payout $payout): bool
    {
        return $user->can('payout.retry');
    }

    public function override(User $user, Payout $payout): bool
    {
        return $user->can('payout.retry');
    }

    public function notifyDesigner(User $user, Payout $payout): bool
    {
        return $user->can('payout.retry');
    }

    public function update(User $user, Payout $payout): bool
    {
        return $user->can('payout.retry');
    }

    public function create(User $user): bool
    {
        // Payouts are gateway-driven only.
        return false;
    }

    public function delete(User $user, Payout $payout): bool
    {
        return false;
    }

    public function forceDelete(User $user, Payout $payout): bool
    {
        return false;
    }
}
