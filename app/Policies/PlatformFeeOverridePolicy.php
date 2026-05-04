<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\PlatformFeeOverride;
use App\Models\User;

/**
 * Per-designer platform-fee override. Both setting (a write) and viewing
 * are finance-team operations — gated by `payout.retry` since no dedicated
 * `fee.override` permission exists yet (using the closest-fitting existing
 * permission rather than expanding the seeded set; super-admin Gate::before
 * still grants blanket access).
 */
class PlatformFeeOverridePolicy
{
    public function viewAny(User $user): bool
    {
        return $user->can('payout.retry');
    }

    public function view(User $user, PlatformFeeOverride $override): bool
    {
        return $user->can('payout.retry');
    }

    public function create(User $user): bool
    {
        return $user->can('payout.retry');
    }

    public function update(User $user, PlatformFeeOverride $override): bool
    {
        return $user->can('payout.retry');
    }

    public function delete(User $user, PlatformFeeOverride $override): bool
    {
        return $user->can('payout.retry');
    }

    public function forceDelete(User $user, PlatformFeeOverride $override): bool
    {
        return false;
    }
}
