<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\DesignerPaymentSurchargeRate;
use App\Models\User;

/**
 * Per-designer override on the country-level Nidlo service fee.
 * Read + write gated on `payout.retry` (finance + super-admin).
 */
class DesignerPaymentSurchargeRatePolicy
{
    public function viewAny(User $user): bool
    {
        return $user->can('payout.retry');
    }

    public function view(User $user, DesignerPaymentSurchargeRate $rate): bool
    {
        return $user->can('payout.retry');
    }

    public function create(User $user): bool
    {
        return $user->can('payout.retry');
    }

    public function update(User $user, DesignerPaymentSurchargeRate $rate): bool
    {
        return $user->can('payout.retry');
    }

    public function delete(User $user, DesignerPaymentSurchargeRate $rate): bool
    {
        return $user->can('payout.retry');
    }

    public function forceDelete(User $user, DesignerPaymentSurchargeRate $rate): bool
    {
        return false;
    }
}
