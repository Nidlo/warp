<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\DeliveryLog;
use App\Models\User;

/**
 * The delivery log is read-only in the admin. Writes are denied outright,
 * because Filament allows any action a policy does not define.
 */
class DeliveryLogPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->can('messaging.view');
    }

    public function view(User $user, DeliveryLog $log): bool
    {
        return $user->can('messaging.view');
    }

    public function create(User $user): bool
    {
        return false;
    }

    public function update(User $user, DeliveryLog $log): bool
    {
        return false;
    }

    public function delete(User $user, DeliveryLog $log): bool
    {
        return false;
    }
}
