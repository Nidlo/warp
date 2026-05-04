<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\Order;
use App\Models\User;

/**
 * Gates Filament admin access to orders. super-admin gets blanket access via
 * `Gate::before` in AppServiceProvider; support + finance can VIEW; only
 * super-admin can run break-glass actions (emergency status edit, refund).
 */
class OrderPolicy
{
    public function viewAny(User $actor): bool
    {
        return $actor->canAny(['user.view', 'payment.view']);
    }

    public function view(User $actor, Order $order): bool
    {
        return $actor->canAny(['user.view', 'payment.view']);
    }

    public function emergencyEdit(User $actor, Order $order): bool
    {
        // Bypasses OrderService::transition() state-machine. Reserved for
        // stuck orders where the normal designer/client flow can't run.
        return $actor->hasRole('super-admin');
    }

    public function refund(User $actor, Order $order): bool
    {
        // Triggers PaymentService::initiateRefund + payout reversal cascade.
        return $actor->hasRole('super-admin');
    }

    public function update(User $actor, Order $order): bool
    {
        // No generic update — use emergencyEdit for status changes.
        return false;
    }

    public function create(User $actor): bool
    {
        // Orders originate from the PWA; admin cannot create.
        return false;
    }

    public function delete(User $actor, Order $order): bool
    {
        return false;
    }

    public function forceDelete(User $actor, Order $order): bool
    {
        return false;
    }
}
