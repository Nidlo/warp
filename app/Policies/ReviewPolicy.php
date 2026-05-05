<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\Review;
use App\Models\User;

/**
 * AD-NIDLO-MOD-07 — Review admin gates. View open to any privileged role;
 * hide requires moderation.remove_content. Reviews are user-created (clients
 * post them) — admin never creates / edits / deletes.
 */
class ReviewPolicy
{
    public function viewAny(User $actor): bool
    {
        return $actor->canAny(['user.view', 'moderation.view']);
    }

    public function view(User $actor, Review $review): bool
    {
        return $actor->canAny(['user.view', 'moderation.view']);
    }

    public function hide(User $actor, Review $review): bool
    {
        return $actor->can('moderation.remove_content');
    }

    public function update(User $actor, Review $review): bool
    {
        return false;
    }

    public function create(User $actor): bool
    {
        return false;
    }

    public function delete(User $actor, Review $review): bool
    {
        return false;
    }

    public function forceDelete(User $actor, Review $review): bool
    {
        return false;
    }
}
