<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\DesignerInvitation;
use App\Models\User;

/**
 * Issuing designer invites decides who may sell on the platform, so only
 * super-admins (granted everything via Gate::before) may see or issue them.
 */
class DesignerInvitationPolicy
{
    public function viewAny(User $actor): bool
    {
        return $actor->hasRole('super-admin');
    }

    public function view(User $actor, DesignerInvitation $invitation): bool
    {
        return $actor->hasRole('super-admin');
    }

    public function create(User $actor): bool
    {
        return $actor->hasRole('super-admin');
    }

    public function update(User $actor, DesignerInvitation $invitation): bool
    {
        return false;
    }

    public function delete(User $actor, DesignerInvitation $invitation): bool
    {
        return $actor->hasRole('super-admin') && $invitation->used_at === null;
    }
}
