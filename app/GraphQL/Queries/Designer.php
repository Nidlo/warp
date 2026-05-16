<?php

declare(strict_types=1);

namespace App\GraphQL\Queries;

use App\Models\User;
use App\Services\Profile\ProfileService;
use Illuminate\Support\Facades\Auth;

final readonly class Designer
{
    public function __construct(
        private ProfileService $profileService,
    ) {}

    /**
     * Public designer profile lookup by slug or UUID.
     *
     * When the requester is NOT the profile owner (which includes every
     * unauthenticated visitor - a friend opening a shared WhatsApp link),
     * sections the designer marked private are scrubbed server-side. The
     * owner sees their full profile so they can review what they have.
     *
     * @param  array{}  $_
     * @param  array{slug: string}  $args
     */
    public function __invoke(mixed $_, array $args): ?User
    {
        $user = $this->profileService->getDesignerBySlug($args['slug']);

        if ($user === null) {
            return null;
        }

        // designerProfile-level scrubbing is centralized in
        // UserPrivateField@designerProfile (the relation batch loader
        // would discard a scrub done here). City lives on the User, so
        // it's gated here for the public view: a non-owner doesn't see
        // the designer's city unless they opted that section in.
        /** @var \App\Models\DesignerProfile|null $profile */
        $profile = $user->designerProfile;
        $isOwner = Auth::id() !== null && Auth::id() === $user->id;

        if ($profile !== null && ! $isOwner && ! $profile->isSectionPublic('city')) {
            $user->city = null;
            $user->country_code = null;
        }

        return $user;
    }
}
