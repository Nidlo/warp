<?php

declare(strict_types=1);

namespace App\GraphQL\Mutations;

use App\Models\User;
use App\Services\Auth\AuthService;
use App\Services\Auth\PhoneValidationService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final readonly class CompleteClientOnboarding
{
    public function __construct(
        private AuthService $authService,
        private PhoneValidationService $phoneValidation,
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
                'email' => 'email',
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

            // Optional phone for email-signup users. Validate + normalise
            // so a stored "0241234567" becomes "+233241234567" - matches
            // how phone OTP signups arrive in the same column. Empty
            // string ignored so the form not filling the field doesn't
            // clobber an existing phone.
            if (! empty($input['phone'])) {
                $rawPhone = trim((string) $input['phone']);
                if ($rawPhone !== '') {
                    if (! $this->phoneValidation->isValid($rawPhone)) {
                        throw ValidationException::withMessages([
                            'phone' => ['Please enter a valid phone number for an active country.'],
                        ]);
                    }
                    $userFields['phone'] = PhoneValidationService::normalize($rawPhone);
                }
            }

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
