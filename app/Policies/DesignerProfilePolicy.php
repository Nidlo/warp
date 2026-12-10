<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\DesignerProfile;
use App\Models\User;

/**
 * Gates Filament admin access to designer profiles. super-admin gets blanket
 * access via Gate::before; other admin actions reuse the user.deactivate
 * permission since this Resource is the moderation surface for designer
 * accounts (toggling acceptance, hiding portfolio, hard-deleting profile).
 */
class DesignerProfilePolicy
{
    public function viewAny(User $actor): bool
    {
        return $actor->can('user.view');
    }

    public function view(User $actor, DesignerProfile $profile): bool
    {
        return $actor->can('user.view');
    }

    public function update(User $actor, DesignerProfile $profile): bool
    {
        return $actor->can('user.deactivate');
    }

    public function toggleAccepting(User $actor, DesignerProfile $profile): bool
    {
        return $actor->can('user.deactivate');
    }

    public function moderatePortfolio(User $actor, DesignerProfile $profile): bool
    {
        return $actor->can('user.deactivate');
    }

    public function forceDeletePortfolioImage(User $actor, DesignerProfile $profile): bool
    {
        // Force-delete removes from JSONB AND triggers eventual ImageKit
        // purge - irreversible in practice. Super-admin only.
        return $actor->hasRole('super-admin');
    }

    public function hardDelete(User $actor, DesignerProfile $profile): bool
    {
        // Hard-delete soft-deletes the DesignerProfile (NOT the user - per
        // CLAUDE.md decision #9 capability model: user keeps client capability)
        // AND cancels every active order. Cascades a refund chain. Super-admin
        // only because it's effectively irreversible at the order layer.
        return $actor->hasRole('super-admin');
    }

    public function delete(User $actor, DesignerProfile $profile): bool
    {
        return $this->hardDelete($actor, $profile);
    }

    public function forceDelete(User $actor, DesignerProfile $profile): bool
    {
        return false;
    }

    public function restore(User $actor, DesignerProfile $profile): bool
    {
        return $actor->hasRole('super-admin');
    }

    public function create(User $actor): bool
    {
        // Designers self-create via becomeDesigner mutation on the PWA.
        return false;
    }
}
