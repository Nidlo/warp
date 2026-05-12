<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\BlueprintOption;
use App\Models\User;

/**
 * Master-data lookup, same shape as SpecializationPolicy. super-admin gets
 * blanket access via Gate::before; support / finance / moderator can read
 * via user.view permission. Only super-admin can curate (create / edit /
 * approve / delete) — the public path is the rate-limited GraphQL mutation
 * which lands new entries in is_pending=true awaiting admin approval here.
 */
class BlueprintOptionPolicy
{
    public function viewAny(User $actor): bool
    {
        return $actor->can('user.view');
    }

    public function view(User $actor, BlueprintOption $option): bool
    {
        return $actor->can('user.view');
    }

    public function create(User $actor): bool
    {
        return $actor->hasRole('super-admin');
    }

    public function update(User $actor, BlueprintOption $option): bool
    {
        return $actor->hasRole('super-admin');
    }

    public function delete(User $actor, BlueprintOption $option): bool
    {
        return $actor->hasRole('super-admin');
    }
}
