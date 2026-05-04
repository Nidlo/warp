<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\Payment;
use App\Models\User;

/**
 * Gates Filament admin access to payments + refunds via Spatie permissions.
 * super-admin gets blanket access via `Gate::before` in AppServiceProvider.
 */
class PaymentPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->canAny(['payment.view', 'refund.view']);
    }

    public function view(User $user, Payment $payment): bool
    {
        return $user->canAny(['payment.view', 'refund.view']);
    }

    public function refund(User $user, Payment $payment): bool
    {
        return $user->can('refund.issue');
    }

    public function reconcile(User $user, Payment $payment): bool
    {
        return $user->can('payment.reconcile');
    }

    public function update(User $user, Payment $payment): bool
    {
        // Use specific abilities (refund / reconcile) instead.
        return $user->can('payment.reconcile');
    }

    public function create(User $user): bool
    {
        // Payments are created by the gateway flow only.
        return false;
    }

    public function delete(User $user, Payment $payment): bool
    {
        return false;
    }

    public function forceDelete(User $user, Payment $payment): bool
    {
        return false;
    }
}
