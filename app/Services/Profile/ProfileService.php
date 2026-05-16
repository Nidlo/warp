<?php

declare(strict_types=1);

namespace App\Services\Profile;

use App\Models\DesignerProfile;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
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

            // Visibility is a partial patch: merge the incoming keys over
            // whatever the designer already had so a toggle for one section
            // doesn't silently reset the others. Only the eight known keys
            // are kept (coerced to bool) so a malformed client payload
            // can't smuggle arbitrary JSON into the column.
            if (array_key_exists('public_visibility', $data) && is_array($data['public_visibility'])) {
                $current = is_array($profile->public_visibility) ? $profile->public_visibility : [];
                $incoming = [];
                foreach (DesignerProfile::DEFAULT_PUBLIC_VISIBILITY as $section => $default) {
                    if (array_key_exists($section, $data['public_visibility'])) {
                        $incoming[$section] = (bool) $data['public_visibility'][$section];
                    }
                }
                $data['public_visibility'] = array_merge($current, $incoming);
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
     * Resolve a designer from a public URL identifier.
     *
     * Accepts the pretty `slug` first; if that misses and the identifier
     * looks like a UUID, falls back to the designer-profile id. The UUID
     * path guarantees a shared link keeps working even before the designer
     * customizes their shop name (when the slug is the auto-generated
     * `designer-xxxxxxxx` token rather than something the sharer typed).
     */
    public function getDesignerBySlug(string $identifier): ?User
    {
        $profile = DesignerProfile::where('slug', $identifier)->first();

        if (! $profile && Str::isUuid($identifier)) {
            $profile = DesignerProfile::find($identifier);
        }

        return $profile?->user;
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
