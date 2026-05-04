<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\Country;
use App\Models\User;

/**
 * Master-data lookup. super-admin gets blanket access via Gate::before;
 * support / finance / moderator can read via user.view permission.
 */
class CountryPolicy
{
    public function viewAny(User $actor): bool
    {
        return $actor->can('user.view');
    }

    public function view(User $actor, Country $country): bool
    {
        return $actor->can('user.view');
    }

    public function create(User $actor): bool
    {
        return $actor->hasRole('super-admin');
    }

    public function update(User $actor, Country $country): bool
    {
        return $actor->hasRole('super-admin');
    }

    public function delete(User $actor, Country $country): bool
    {
        // Hard-delete a country would orphan users + cities; super-admin only,
        // and the UI confirmation should make the implication clear.
        return $actor->hasRole('super-admin');
    }

    public function flushPhoneCache(User $actor): bool
    {
        return $actor->hasRole('super-admin');
    }
}
