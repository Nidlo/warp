<?php

declare(strict_types=1);

namespace App\GraphQL\Types;

use App\Models\User;
use Illuminate\Support\Facades\Auth;

/**
 * Field-level resolvers for sensitive User attributes.
 *
 * Returns the raw column only when the viewer is the user themselves.
 * For every other caller (unauthenticated visitors hitting `designer(slug)`,
 * other designers running `me` against someone else's record, etc.) we
 * return null. Order/Conversation contexts surface phone via their own
 * shapes (Order.client_phone, ClientSearchResult.phone) — those are
 * intentional and unaffected.
 *
 * Closes the audit's BE-C1 finding: phone/email/location no longer leak
 * via the public `designer(slug): User` query.
 */
final readonly class UserPrivateField
{
    public function phone(User $user): ?string
    {
        return $this->isSelf($user) ? $user->phone : null;
    }

    public function email(User $user): ?string
    {
        return $this->isSelf($user) ? $user->email : null;
    }

    public function locationLat(User $user): ?float
    {
        return $this->isSelf($user) ? (float) $user->location_lat : null;
    }

    public function locationLng(User $user): ?float
    {
        return $this->isSelf($user) ? (float) $user->location_lng : null;
    }

    /**
     * QA-AD-USER-012 — true when the current viewer (the user resolving
     * `me`) is the result of an admin's impersonation session. Only set
     * for the self-resolution path so an arbitrary `designer(slug)` query
     * never leaks the impersonation state of another account.
     */
    public function isImpersonated(User $user): bool
    {
        if (! $this->isSelf($user)) {
            return false;
        }

        return $user->isImpersonated();
    }

    /**
     * QA-AD-USER-012 — email of the admin who initiated this impersonation
     * session. Powers the FE banner ("Acting as X — return as <admin>").
     * Only set on the self path; null otherwise.
     */
    public function impersonatorEmail(User $user): ?string
    {
        if (! $this->isSelf($user) || ! $user->isImpersonated()) {
            return null;
        }

        // Stashed by ImpersonationController::start at impersonate-time.
        // Falls back to looking up the impersonator from the lab404 manager
        // when the session entry was lost (older sessions, manual surgery).
        $stashed = session('impersonation_admin_email');
        if (is_string($stashed) && $stashed !== '') {
            return $stashed;
        }

        $impersonator = app(\Lab404\Impersonate\Services\ImpersonateManager::class)
            ->getImpersonator();

        return $impersonator?->email;
    }

    private function isSelf(User $user): bool
    {
        return Auth::check() && Auth::id() === $user->id;
    }
}
