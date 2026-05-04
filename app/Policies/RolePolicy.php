<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\User;
use Spatie\Permission\Models\Role;

/**
 * Spatie Role admin gate. View open to any privileged role; create/update/
 * delete to super-admin via Gate::before. The "super-admin" role itself is
 * additionally locked from rename + delete in the Edit page + DeleteAction
 * `before` hooks (Gate::before would let super-admin rename their own role,
 * but the UI guards prevent it to avoid lockout).
 */
class RolePolicy
{
    public function viewAny(User $actor): bool
    {
        return $actor->can('user.view');
    }

    public function view(User $actor, Role $role): bool
    {
        return $actor->can('user.view');
    }

    public function create(User $actor): bool
    {
        return $actor->hasRole('super-admin');
    }

    public function update(User $actor, Role $role): bool
    {
        return $actor->hasRole('super-admin');
    }

    public function delete(User $actor, Role $role): bool
    {
        return $actor->hasRole('super-admin');
    }

    public function forceDelete(User $actor, Role $role): bool
    {
        return false;
    }
}
