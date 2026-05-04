<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\Specialization;
use App\Models\User;

/**
 * Master-data lookup. super-admin gets blanket access via Gate::before;
 * support / finance / moderator can read via user.view permission.
 */
class SpecializationPolicy
{
    public function viewAny(User $actor): bool
    {
        return $actor->can('user.view');
    }

    public function view(User $actor, Specialization $specialization): bool
    {
        return $actor->can('user.view');
    }

    public function create(User $actor): bool
    {
        return $actor->hasRole('super-admin');
    }

    public function update(User $actor, Specialization $specialization): bool
    {
        return $actor->hasRole('super-admin');
    }

    public function delete(User $actor, Specialization $specialization): bool
    {
        return $actor->hasRole('super-admin');
    }
}
