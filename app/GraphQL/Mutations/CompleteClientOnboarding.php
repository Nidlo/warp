<?php

declare(strict_types=1);

namespace App\GraphQL\Mutations;

use App\Models\User;
use App\Services\Auth\AuthService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

final readonly class CompleteClientOnboarding
{
    public function __construct(
        private AuthService $authService,
    ) {}

    /**
     * @param  array{input: array<string, mixed>}  $args
     */
    public function __invoke(mixed $_, array $args): User
    {
        /** @var User $user */
        $user = Auth::user();
        $input = $args['input'];

        return DB::transaction(function () use ($user, $input) {
            // Update user-level fields
            $userFields = [];

            $fieldMap = [
                'firstName' => 'first_name',
                'lastName' => 'last_name',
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

            foreach ($fieldMap as $gqlKey => $dbKey) {
                if (array_key_exists($gqlKey, $input) && $input[$gqlKey] !== null) {
                    $userFields[$dbKey] = $input[$gqlKey];
                }
            }

            // Phone and email are not set here: an unverified contact could
            // claim someone else's orders. They change through the verified
            // contact flow (requestContactChange / confirmContactChange).

            if (! empty($input['termsAccepted'])) {
                $userFields['terms_accepted_at'] = now();
                $userFields['terms_accepted_version'] = $input['termsVersion'] ?? config('legal.terms_version');
            }

            if ($userFields !== []) {
                $user->update($userFields);
            }

            // Create/update client profile with fashion-specific data
            $profileFields = [];

            $profileMap = [
                'fashionInterests' => 'fashion_interests',
                'bodyType' => 'body_type',
                'budgetMin' => 'budget_min',
                'budgetMax' => 'budget_max',
                'genderPreference' => 'gender_preference',
                'styleNotes' => 'style_notes',
            ];

            foreach ($profileMap as $gqlKey => $dbKey) {
                if (array_key_exists($gqlKey, $input) && $input[$gqlKey] !== null) {
                    $profileFields[$dbKey] = $input[$gqlKey];
                }
            }

            $user->clientProfile()->updateOrCreate(
                ['user_id' => $user->id],
                $profileFields,
            );

            // Mark as onboarded
            return $this->authService->completeOnboarding($user);
        });
    }
}
