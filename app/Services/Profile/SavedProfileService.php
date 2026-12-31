<?php

declare(strict_types=1);

namespace App\Services\Profile;

use App\Enums\FeatureKey;
use App\Models\DesignerProfile;
use App\Models\Organization;
use App\Models\SavedProfile;
use App\Models\User;
use App\Services\FeatureSwitches;
use GraphQL\Error\Error;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * The designers and ateliers a person saved. Only what the public can open
 * may be saved, and whatever stops being public drops out of the list.
 */
class SavedProfileService
{
    public const MAX_SAVED = 200;

    public const UNAVAILABLE = 'This profile is no longer available.';

    public const LIMIT_REACHED = 'You can save up to '.self::MAX_SAVED.' profiles. Remove one to save another.';

    public function __construct(private readonly FeatureSwitches $features) {}

    public function setDesigner(User $user, string $designerId, bool $saved): bool
    {
        return $this->set($user, 'designer_id', $designerId, $saved, fn (): bool => User::query()
            ->whereKey($designerId)
            ->whereHas('designerProfile', fn ($profile) => $profile->whereNotNull('slug'))
            ->exists());
    }

    public function setAtelier(User $user, string $atelierId, bool $saved): bool
    {
        return $this->set($user, 'organization_id', $atelierId, $saved, function () use ($atelierId): bool {
            $atelier = Organization::query()->find($atelierId);

            return $atelier !== null && $this->isOpen($atelier);
        });
    }

    /**
     * Ids of every designer and atelier the person saved.
     *
     * @return list<string>
     */
    public function ids(User $user): array
    {
        return array_values($user->savedProfiles()
            ->get(['designer_id', 'organization_id'])
            ->map(fn (SavedProfile $row): string => (string) ($row->designer_id ?? $row->organization_id))
            ->all());
    }

    /**
     * What the person saved, newest first.
     *
     * @return array{designers: list<User>, ateliers: list<Organization>}
     */
    public function list(User $user): array
    {
        /** @var Collection<int, SavedProfile> $rows */
        $rows = $user->savedProfiles()
            ->with(['designer.designerProfile', 'organization'])
            ->orderByDesc('id')
            ->get();

        return [
            'designers' => array_values($rows
                ->pluck('designer')
                ->filter(fn (?User $designer): bool => $designer !== null && $this->hasPublicPage($designer))
                ->map(fn (User $designer): User => $this->publicView($designer))
                ->all()),
            'ateliers' => array_values($rows
                ->pluck('organization')
                ->filter(fn (?Organization $atelier): bool => $atelier !== null && $this->isOpen($atelier))
                ->all()),
        ];
    }

    /**
     * @param  'designer_id'|'organization_id'  $column
     * @param  callable(): bool  $isAvailable
     */
    private function set(User $user, string $column, string $profileId, bool $saved, callable $isAvailable): bool
    {
        if (! Str::isUuid($profileId)) {
            throw new Error(self::UNAVAILABLE);
        }

        $existing = $user->savedProfiles()->where($column, $profileId);

        if (! $saved) {
            $existing->delete();

            return false;
        }

        if ($existing->exists()) {
            return true;
        }

        if (! $isAvailable()) {
            throw new Error(self::UNAVAILABLE);
        }

        if ($user->savedProfiles()->count() >= self::MAX_SAVED) {
            throw new Error(self::LIMIT_REACHED);
        }

        $user->savedProfiles()->createOrFirst([$column => $profileId]);

        return true;
    }

    /** The same test the public atelier page uses. */
    private function isOpen(Organization $atelier): bool
    {
        return $this->features->isOn(FeatureKey::Ateliers, null, $atelier);
    }

    private function hasPublicPage(User $designer): bool
    {
        /** @var DesignerProfile|null $profile */
        $profile = $designer->designerProfile;

        return $profile?->slug !== null;
    }

    /** Clears the sections the designer keeps private from this in-memory copy. */
    private function publicView(User $designer): User
    {
        /** @var DesignerProfile $profile */
        $profile = $designer->designerProfile;
        $profile->applyPublicVisibility();

        if (! $profile->isSectionPublic('city')) {
            $designer->city = null;
        }

        return $designer;
    }
}
