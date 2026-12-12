<?php

declare(strict_types=1);

namespace App\GraphQL\Mutations;

use App\Models\User;
use Illuminate\Support\Facades\Auth;

final readonly class UpdateMyInfo
{
    /**
     * Update basic user-level fields for any authenticated user.
     *
     * @param  array{input: array<string, mixed>}  $args
     */
    public function __invoke(mixed $_, array $args): User
    {
        /** @var User $user */
        $user = Auth::user();
        $input = $args['input'];

        $fieldMap = [
            'firstName' => 'first_name',
            'lastName' => 'last_name',
            'otherNames' => 'other_names',
            // Email is not set here: an unverified email could claim someone
            // else's orders. It changes through the verified contact flow.
            'city' => 'city',
            'addressLine' => 'address_line',
            'region' => 'region',
            'postalCode' => 'postal_code',
            'formattedAddress' => 'formatted_address',
            'countryCode' => 'country_code',
            'locationLat' => 'location_lat',
            'locationLng' => 'location_lng',
            'referralSource' => 'referral_source',
        ];

        $fields = [];

        foreach ($fieldMap as $gqlKey => $dbKey) {
            if (array_key_exists($gqlKey, $input)) {
                $fields[$dbKey] = $input[$gqlKey];
            }
        }

        if ($fields !== []) {
            $user->update($fields);
        }

        return $user->refresh();
    }
}
