<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\Organization;
use App\Models\User;

/**
 * Admin panel access to ateliers: staff may read, never change. Owners
 * act on their ateliers through AtelierService, which checks ownership
 * directly so the super-admin Gate bypass never applies to them.
 */
class OrganizationPolicy
{
    public function viewAny(User $actor): bool
    {
        return $actor->can('user.view');
    }

    public function view(User $actor, Organization $atelier): bool
    {
        return $actor->can('user.view');
    }

    public function create(User $actor): bool
    {
        return false;
    }

    public function update(User $actor, Organization $atelier): bool
    {
        return false;
    }

    public function delete(User $actor, Organization $atelier): bool
    {
        return false;
    }

    public function restore(User $actor, Organization $atelier): bool
    {
        return false;
    }

    public function forceDelete(User $actor, Organization $atelier): bool
    {
        return false;
    }
}
