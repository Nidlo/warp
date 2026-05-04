<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\User;

/**
 * Gates Filament admin access to the user catalog. Super-admin gets blanket
 * access via `Gate::before` in AppServiceProvider; finer-grained gates check
 * Spatie permissions. RTBF (right-to-be-forgotten) and force-delete are
 * deliberately super-admin-only — they cascade to Fitscan and ImageKit and
 * cannot be undone.
 */
class UserPolicy
{
    public function viewAny(User $actor): bool
    {
        return $actor->can('user.view');
    }

    public function view(User $actor, User $target): bool
    {
        return $actor->can('user.view');
    }

    public function update(User $actor, User $target): bool
    {
        return $actor->can('user.deactivate');
    }

    public function suspend(User $actor, User $target): bool
    {
        // Don't allow self-suspend (admin would lock themselves out).
        if ($actor->id === $target->id) {
            return false;
        }

        return $actor->can('user.deactivate');
    }

    public function forceLogout(User $actor, User $target): bool
    {
        if ($actor->id === $target->id) {
            return false;
        }

        return $actor->can('user.deactivate');
    }

    public function trustLevel(User $actor, User $target): bool
    {
        return $actor->can('user.deactivate');
    }

    public function gdprExport(User $actor, User $target): bool
    {
        return $actor->can('user.deactivate');
    }

    public function impersonate(User $actor, User $target): bool
    {
        if ($actor->id === $target->id) {
            return false;
        }

        return $actor->can('user.impersonate');
    }

    public function rtbf(User $actor, User $target): bool
    {
        if ($actor->id === $target->id) {
            return false;
        }

        // RTBF cascades to Fitscan + ImageKit and is irreversible after the
        // 30-day soft-delete window. Super-admin only — no Spatie permission
        // covers this; rely on Gate::before for the role check.
        return $actor->hasRole('super-admin');
    }

    public function restore(User $actor, User $target): bool
    {
        // Restore reverses an RTBF soft-delete within the 30-day recovery
        // window. Same gate as RTBF — super-admin only — because undoing a
        // GDPR action also needs careful auditing.
        return $actor->hasRole('super-admin');
    }

    public function delete(User $actor, User $target): bool
    {
        return $this->rtbf($actor, $target);
    }

    public function forceDelete(User $actor, User $target): bool
    {
        // Hard delete bypasses the recovery window. Reserved for the
        // physical-purge cron, not the admin UI.
        return false;
    }

    public function create(User $actor): bool
    {
        // Users sign up themselves via the PWA. Admin creating users opens
        // an attack surface (privileged account spawning) — disallow.
        return false;
    }
}
