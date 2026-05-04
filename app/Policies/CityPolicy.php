<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\City;
use App\Models\User;

/**
 * Master-data lookup. super-admin gets blanket access via Gate::before;
 * support / finance / moderator can read via user.view permission.
 */
class CityPolicy
{
    public function viewAny(User $actor): bool
    {
        return $actor->can('user.view');
    }

    public function view(User $actor, City $city): bool
    {
        return $actor->can('user.view');
    }

    public function create(User $actor): bool
    {
        return $actor->hasRole('super-admin');
    }

    public function update(User $actor, City $city): bool
    {
        return $actor->hasRole('super-admin');
    }

    public function delete(User $actor, City $city): bool
    {
        return $actor->hasRole('super-admin');
    }
}
