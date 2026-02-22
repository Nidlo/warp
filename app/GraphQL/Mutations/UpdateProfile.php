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
     * @param  array{input: array}  $args
     */
    public function __invoke(mixed $_, array $args): DesignerProfile
    {
        $user = Auth::user();
        $input = $args['input'];

        // Map camelCase GraphQL input to snake_case service layer
        $data = [];

        if (array_key_exists('firstName', $input)) {
            $data['first_name'] = $input['firstName'];
        }
        if (array_key_exists('lastName', $input)) {
            $data['last_name'] = $input['lastName'];
        }
        if (array_key_exists('otherNames', $input)) {
            $data['other_names'] = $input['otherNames'];
        }
        if (array_key_exists('displayName', $input)) {
            $data['display_name'] = $input['displayName'];
        }
        if (array_key_exists('bio', $input)) {
            $data['bio'] = $input['bio'];
        }
        if (array_key_exists('specializations', $input)) {
            $data['specializations'] = $input['specializations'];
        }
        if (array_key_exists('pricingMin', $input)) {
            $data['pricing_min'] = $input['pricingMin'];
        }
        if (array_key_exists('pricingMax', $input)) {
            $data['pricing_max'] = $input['pricingMax'];
        }
        if (array_key_exists('city', $input)) {
            $data['city'] = $input['city'];
        }
        if (array_key_exists('locationLat', $input)) {
            $data['location_lat'] = $input['locationLat'];
        }
        if (array_key_exists('locationLng', $input)) {
            $data['location_lng'] = $input['locationLng'];
        }
        if (array_key_exists('isAcceptingOrders', $input)) {
            $data['is_accepting_orders'] = $input['isAcceptingOrders'];
        }
        if (array_key_exists('equipment', $input)) {
            $data['equipment'] = $input['equipment'];
        }

        return $this->profileService->updateProfile($user, $data);
    }
}
