<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\Report;
use App\Models\User;

/**
 * AD-NIDLO-MOD-* - Report admin queue gates. View open to support+moderator+
 * super-admin (canAny user.view OR moderation.view); workflow actions
 * require moderation.remove_content. Reports are immutable from admin -
 * only resolve / dismiss; no edit / delete.
 */
class ReportPolicy
{
    public function viewAny(User $actor): bool
    {
        return $actor->canAny(['user.view', 'moderation.view']);
    }

    public function view(User $actor, Report $report): bool
    {
        return $actor->canAny(['user.view', 'moderation.view']);
    }

    public function resolve(User $actor, Report $report): bool
    {
        return $actor->can('moderation.remove_content');
    }

    public function dismiss(User $actor, Report $report): bool
    {
        return $actor->can('moderation.remove_content');
    }

    public function hideTarget(User $actor, Report $report): bool
    {
        return $actor->can('moderation.remove_content');
    }

    public function update(User $actor, Report $report): bool
    {
        return false;
    }

    public function create(User $actor): bool
    {
        return false;
    }

    public function delete(User $actor, Report $report): bool
    {
        return false;
    }

    public function forceDelete(User $actor, Report $report): bool
    {
        return false;
    }
}
