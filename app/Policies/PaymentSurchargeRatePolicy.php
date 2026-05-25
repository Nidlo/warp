<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\PaymentSurchargeRate;
use App\Models\User;

/**
 * Country-level Nidlo service-fee rate. Read + write gated on
 * `payout.retry` (finance + super-admin) - same lever as the
 * sibling PlatformFeeOverridePolicy. Super-admin Gate::before
 * still grants blanket access.
 */
class PaymentSurchargeRatePolicy
{
    public function viewAny(User $user): bool
    {
        return $user->can('payout.retry');
    }

    public function view(User $user, PaymentSurchargeRate $rate): bool
    {
        return $user->can('payout.retry');
    }

    public function create(User $user): bool
    {
        return $user->can('payout.retry');
    }

    public function update(User $user, PaymentSurchargeRate $rate): bool
    {
        return $user->can('payout.retry');
    }

    public function delete(User $user, PaymentSurchargeRate $rate): bool
    {
        return $user->can('payout.retry');
    }

    public function forceDelete(User $user, PaymentSurchargeRate $rate): bool
    {
        return false;
    }
}
