<?php

declare(strict_types=1);

namespace App\GraphQL\Types;

use App\Models\DesignerProfile;
use App\Models\User;
use App\Services\Context\ActiveContext;
use App\Services\FeatureSwitches;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Auth;

/**
 * Field-level resolvers for sensitive User attributes.
 *
 * Returns the raw column only when the viewer is the user themselves.
 * For every other caller (unauthenticated visitors hitting `designer(slug)`,
 * other designers running `me` against someone else's record, etc.) we
 * return null. Order/Conversation contexts surface phone via their own
 * shapes (Order.client_phone, ClientSearchResult.phone). Those are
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

    public function addressLine(User $user): ?string
    {
        return $this->isSelf($user) ? $user->address_line : null;
    }

    public function postalCode(User $user): ?string
    {
        return $this->isSelf($user) ? $user->postal_code : null;
    }

    public function formattedAddress(User $user): ?string
    {
        return $this->isSelf($user) ? $user->formatted_address : null;
    }

    /**
     * Body height is health-adjacent personal data. Reviewers and clients
     * reach the public graph through reviews and designer pages, so only
     * the user sees their own value.
     */
    public function heightCm(User $user): ?int
    {
        return $this->isSelf($user) && $user->height_cm !== null ? (int) $user->height_cm : null;
    }

    /**
     * @return array<string, string>|null
     */
    public function tourProgress(User $user): ?array
    {
        return $this->isSelf($user) ? $user->tour_progress : null;
    }

    public function phoneVerifiedAt(User $user): ?CarbonInterface
    {
        return $this->isSelf($user) ? $user->phone_verified_at : null;
    }

    public function emailVerifiedAt(User $user): ?CarbonInterface
    {
        return $this->isSelf($user) ? $user->email_verified_at : null;
    }

    public function onboardedAt(User $user): ?CarbonInterface
    {
        return $this->isSelf($user) ? $user->onboarded_at : null;
    }

    public function termsAcceptedAt(User $user): ?CarbonInterface
    {
        return $this->isSelf($user) ? $user->terms_accepted_at : null;
    }

    public function termsAcceptedVersion(User $user): ?string
    {
        return $this->isSelf($user) ? $user->terms_accepted_version : null;
    }

    /**
     * QA-AD-USER-012: true when the current viewer (the user resolving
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
     * QA-AD-USER-012: email of the admin who initiated this impersonation
     * session. Powers the FE banner ("Acting as X, return as <admin>").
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

    public function activeContext(User $user): ?string
    {
        return $this->isSelf($user) && app()->bound(ActiveContext::class)
            ? app(ActiveContext::class)->value()
            : null;
    }

    public function isClient(User $user): bool
    {
        return $this->isSelf($user) && $user->clientProfile()->exists();
    }

    /**
     * @return list<string>
     */
    public function features(User $user): array
    {
        return $this->isSelf($user) ? app(FeatureSwitches::class)->enabledFor($user) : [];
    }

    /**
     * Resolve the designer profile with public-visibility enforcement.
     *
     * Resolved here as a field (instead of `@hasOne`) on purpose: the
     * relation batch loader re-queries the row and would discard an
     * in-memory scrub, so the only reliable place to hide private
     * sections is at the moment we hand the model to GraphQL. The owner
     * (and the owner only) sees the unscrubbed profile so they can review
     * what they've saved; everyone else gets the privacy-filtered view.
     */
    public function designerProfile(User $user): ?DesignerProfile
    {
        /** @var DesignerProfile|null $profile */
        $profile = $user->designerProfile;

        if ($profile === null) {
            return null;
        }

        if (! $this->isSelf($user)) {
            $profile->applyPublicVisibility();
        }

        return $profile;
    }

    private function isSelf(User $user): bool
    {
        return Auth::check() && Auth::id() === $user->id;
    }
}
