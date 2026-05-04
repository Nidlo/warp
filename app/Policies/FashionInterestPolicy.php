<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\FashionInterest;
use App\Models\User;

/**
 * Master-data lookup. super-admin gets blanket access via Gate::before;
 * support / finance / moderator can read via user.view permission.
 */
class FashionInterestPolicy
{
    public function viewAny(User $actor): bool
    {
        return $actor->can('user.view');
    }

    public function view(User $actor, FashionInterest $interest): bool
    {
        return $actor->can('user.view');
    }

    public function create(User $actor): bool
    {
        return $actor->hasRole('super-admin');
    }

    public function update(User $actor, FashionInterest $interest): bool
    {
        return $actor->hasRole('super-admin');
    }

    public function delete(User $actor, FashionInterest $interest): bool
    {
        return $actor->hasRole('super-admin');
    }
}
