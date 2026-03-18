<?php

declare(strict_types=1);

namespace App\Services\Profile;

use App\Models\DesignerProfile;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ProfileService
{
    /**
     * Update a designer's profile fields and recalculate completeness.
     *
     * @param  array<string, mixed>  $data
     */
    public function updateProfile(User $user, array $data): DesignerProfile
    {
        $profile = $this->ensureDesignerProfile($user);

        return DB::transaction(function () use ($user, $profile, $data) {
            // Separate user-level fields from profile-level fields
            $userFields = [];

            $userLevelFields = [
                'first_name', 'last_name', 'other_names', 'city',
                'address_line', 'region', 'postal_code', 'formatted_address', 'country_code',
                'location_lat', 'location_lng',
            ];

            foreach ($userLevelFields as $field) {
                if (array_key_exists($field, $data)) {
                    $userFields[$field] = $data[$field];
                    unset($data[$field]);
                }
            }

            if ($userFields !== []) {
                $user->update($userFields);
            }

            // Validate specializations are strings (slugs from DB)
            if (isset($data['specializations']) && is_array($data['specializations'])) {
                $data['specializations'] = array_values(array_unique($data['specializations']));
            }

            // Validate pricing range
            if (isset($data['pricing_min'], $data['pricing_max'])) {
                if ($data['pricing_min'] > $data['pricing_max']) {
                    throw ValidationException::withMessages([
                        'pricing_min' => ['Minimum price cannot exceed maximum price.'],
                    ]);
                }
            }

            $profile->update($data);
            $profile->recalculateCompleteness();

            return $profile->refresh();
        });
    }

    /**
     * Update the user's avatar URL and recalculate profile completeness.
     */
    public function updateAvatar(User $user, string $avatarUrl): User
    {
        $user->update(['avatar_url' => $avatarUrl]);

        if ($user->isDesigner() && $user->designerProfile) {
            $user->designerProfile->recalculateCompleteness();
        }

        return $user->refresh();
    }

    /**
     * Toggle the designer's accepting orders status.
     */
    public function toggleAcceptingOrders(User $user, bool $accepting): DesignerProfile
    {
        $profile = $this->ensureDesignerProfile($user);
        $profile->update(['is_accepting_orders' => $accepting]);

        return $profile->refresh();
    }

    /**
     * Get a designer by slug via their designer profile.
     */
    public function getDesignerBySlug(string $slug): ?User
    {
        $profile = DesignerProfile::where('slug', $slug)->first();

        if (! $profile) {
            return null;
        }

        return $profile->user;
    }

    /**
     * Ensure the user is a designer and has a profile.
     *
     * @throws \RuntimeException
     */
    private function ensureDesignerProfile(User $user): DesignerProfile
    {
        if (! $user->isDesigner()) {
            throw new \RuntimeException('Only designers can manage profiles.');
        }

        $profile = $user->designerProfile;

        if (! $profile) {
            throw new \RuntimeException('Designer profile not found.');
        }

        return $profile;
    }
}
