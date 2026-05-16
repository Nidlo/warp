<?php

declare(strict_types=1);

namespace App\GraphQL\Mutations;

use App\Models\DesignerProfile;
use App\Services\Profile\ProfileService;
use Illuminate\Support\Facades\Auth;

final readonly class UpdateProfile
{
    public function __construct(
        private ProfileService $profileService,
    ) {}

    /**
     * @param  array{}  $_
     * @param  array{input: array<string, mixed>}  $args
     */
    public function __invoke(mixed $_, array $args): DesignerProfile
    {
        $user = Auth::user();
        $input = $args['input'];

        $fieldMap = [
            // User-level fields
            'firstName' => 'first_name',
            'lastName' => 'last_name',
            'otherNames' => 'other_names',
            'city' => 'city',
            'addressLine' => 'address_line',
            'region' => 'region',
            'postalCode' => 'postal_code',
            'formattedAddress' => 'formatted_address',
            'countryCode' => 'country_code',
            'locationLat' => 'location_lat',
            'locationLng' => 'location_lng',
            // Designer profile fields
            'displayName' => 'display_name',
            'bio' => 'bio',
            'specializations' => 'specializations',
            'pricingMin' => 'pricing_min',
            'pricingMax' => 'pricing_max',
            'isAcceptingOrders' => 'is_accepting_orders',
            'equipment' => 'equipment',
            'yearsOfExperience' => 'years_of_experience',
            'experienceLevel' => 'experience_level',
            'certifications' => 'certifications',
            'training' => 'training',
            'education' => 'education',
            'workshopName' => 'workshop_name',
            'workshopAddress' => 'workshop_address',
            'workshopLat' => 'workshop_lat',
            'workshopLng' => 'workshop_lng',
            'languages' => 'languages',
            'socialLinks' => 'social_links',
            'publicVisibility' => 'public_visibility',
        ];

        $data = [];

        foreach ($fieldMap as $gqlKey => $dbKey) {
            if (array_key_exists($gqlKey, $input)) {
                $data[$dbKey] = $input[$gqlKey];
            }
        }

        return $this->profileService->updateProfile($user, $data);
    }
}
