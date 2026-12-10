<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\Dispute;
use App\Models\User;

/**
 * AD-NIDLO-DISPUTE-* - Dispute admin gates. View open to any user holding
 * dispute.view OR user.view (support / finance / moderator inherit). Workflow
 * actions (assign / investigate / resolve / close) require dispute.resolve
 * (support + super-admin). super-admin gets a Gate::before pass for all.
 */
class DisputePolicy
{
    public function viewAny(User $actor): bool
    {
        return $actor->canAny(['dispute.view', 'user.view']);
    }

    public function view(User $actor, Dispute $dispute): bool
    {
        return $actor->canAny(['dispute.view', 'user.view']);
    }

    public function openDispute(User $actor, Dispute $dispute): bool
    {
        return $actor->canAny(['dispute.view', 'user.view']);
    }

    public function assignTo(User $actor, Dispute $dispute): bool
    {
        return $actor->can('dispute.resolve');
    }

    public function investigate(User $actor, Dispute $dispute): bool
    {
        return $actor->can('dispute.resolve');
    }

    public function resolve(User $actor, Dispute $dispute): bool
    {
        return $actor->can('dispute.resolve');
    }

    public function close(User $actor, Dispute $dispute): bool
    {
        return $actor->can('dispute.resolve');
    }

    public function update(User $actor, Dispute $dispute): bool
    {
        // No generic update - use specific workflow actions.
        return false;
    }

    public function create(User $actor): bool
    {
        // Disputes are opened via the PWA / API (Phase 2); admin doesn't create.
        return false;
    }

    public function delete(User $actor, Dispute $dispute): bool
    {
        return false;
    }

    public function forceDelete(User $actor, Dispute $dispute): bool
    {
        return false;
    }
}
