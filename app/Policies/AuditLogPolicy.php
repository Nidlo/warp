<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\AuditLog;
use App\Models\User;

/**
 * AuditLog is the immutable trail of admin actions. The application layer
 * writes via LogsAdminActions; admins can never mutate. View is open to any
 * privileged role (user.view permission gates entry; AdminPanelProvider's
 * canAccessPanel guard ensures only admin-tier roles arrive here).
 *
 * Note: super-admin gets Gate::before pass for view, but mutation methods
 * here ALSO have no UI path (Resource exposes only index + view pages, no
 * create/edit/delete) — that's the actual immutability guarantee.
 */
class AuditLogPolicy
{
    public function viewAny(User $actor): bool
    {
        return $actor->can('user.view');
    }

    public function view(User $actor, AuditLog $log): bool
    {
        return $actor->can('user.view');
    }

    public function create(User $actor): bool
    {
        return false;
    }

    public function update(User $actor, AuditLog $log): bool
    {
        return false;
    }

    public function delete(User $actor, AuditLog $log): bool
    {
        return false;
    }

    public function forceDelete(User $actor, AuditLog $log): bool
    {
        return false;
    }
}
