<?php

declare(strict_types=1);

use App\Models\Country;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;

uses(RefreshDatabase::class);

beforeEach(function () {
    Cache::forget('active_countries');

    Country::create([
        'name' => 'Ghana',
        'iso2' => 'GH',
        'iso3' => 'GHA',
        'phone_code' => '233',
        'is_active' => true,
        'phone_digits' => 10,
        'phone_starts_with_zero' => true,
    ]);
});

it('completes client onboarding with basic info', function () {
    $user = User::create([
        'phone' => '+233241234567',
        'is_verified' => true,
    ]);

    $response = $this->actingAs($user, 'sanctum')->postJson('/graphql', [
        'query' => '
            mutation ($input: CompleteClientOnboardingInput!) {
                completeClientOnboarding(input: $input) {
                    id
                    firstName
                    lastName
                    isOnboarded
                }
            }
        ',
        'variables' => [
            'input' => [
                'firstName' => 'Ama',
                'lastName' => 'Mensah',
                'termsAccepted' => true,
            ],
        ],
    ]);

    $response->assertOk();
    $response->assertJsonMissingPath('errors');
    $data = $response->json('data.completeClientOnboarding');
    expect($data['firstName'])->toBe('Ama')
        ->and($data['lastName'])->toBe('Mensah')
        ->and($data['isOnboarded'])->toBeTrue();

    $this->assertDatabaseHas('users', [
        'id' => $user->id,
        'first_name' => 'Ama',
        'last_name' => 'Mensah',
    ]);
});

it('completes client onboarding with all fields', function () {
    $user = User::create([
        'phone' => '+233241234567',
        'is_verified' => true,
    ]);

    $response = $this->actingAs($user, 'sanctum')->postJson('/graphql', [
        'query' => '
            mutation ($input: CompleteClientOnboardingInput!) {
                completeClientOnboarding(input: $input) {
                    id
                    firstName
                    lastName
                    email
                    city
                    isOnboarded
                }
            }
        ',
        'variables' => [
            'input' => [
                'firstName' => 'Ama',
                'lastName' => 'Mensah',
                'email' => 'ama@example.com',
                'city' => 'Accra',
                'locationLat' => 5.6037,
                'locationLng' => -0.187,
                'formattedAddress' => 'Accra, Ghana',
                'region' => 'Greater Accra',
                'countryCode' => 'GH',
                'fashionInterests' => ['Kaba & Slit', 'Wedding Dress'],
                'genderPreference' => 'women',
                'referralSource' => 'friend',
                'termsAccepted' => true,
            ],
        ],
    ]);

    $response->assertOk();
    $response->assertJsonMissingPath('errors');
    $data = $response->json('data.completeClientOnboarding');
    expect($data['email'])->toBe('ama@example.com')
        ->and($data['city'])->toBe('Accra')
        ->and($data['isOnboarded'])->toBeTrue();

    $this->assertDatabaseHas('client_profiles', [
        'user_id' => $user->id,
    ]);

    $profile = $user->refresh()->clientProfile;
    expect($profile->fashion_interests)->toBe(['Kaba & Slit', 'Wedding Dress'])
        ->and($profile->gender_preference)->toBe('women');
});

it('sets terms_accepted_at when termsAccepted is true', function () {
    $user = User::create([
        'phone' => '+233241234567',
        'is_verified' => true,
    ]);

    $this->actingAs($user, 'sanctum')->postJson('/graphql', [
        'query' => '
            mutation ($input: CompleteClientOnboardingInput!) {
                completeClientOnboarding(input: $input) {
                    id
                    isOnboarded
                }
            }
        ',
        'variables' => [
            'input' => [
                'firstName' => 'Ama',
                'lastName' => 'Mensah',
                'termsAccepted' => true,
            ],
        ],
    ]);

    $user->refresh();
    expect($user->terms_accepted_at)->not()->toBeNull();
});

it('requires authentication', function () {
    $response = $this->postJson('/graphql', [
        'query' => '
            mutation ($input: CompleteClientOnboardingInput!) {
                completeClientOnboarding(input: $input) {
                    id
                }
            }
        ',
        'variables' => [
            'input' => [
                'firstName' => 'Ama',
                'lastName' => 'Mensah',
            ],
        ],
    ]);

    $response->assertOk();
    expect($response->json('errors'))->not()->toBeEmpty();
});

it('persists an optional phone supplied during client onboarding (email-signup path)', function () {
    // Email-OTP signup users land in onboarding with email set + phone
    // null. The form now offers an optional phone input; supplied
    // values go through PhoneValidationService so "0241234567" lands
    // on users.phone as "+233241234567", same as a phone-OTP signup.
    $user = User::create([
        'email' => 'email-signup@example.com',
        'is_verified' => true,
    ]);

    $response = $this->actingAs($user, 'sanctum')->postJson('/graphql', [
        'query' => '
            mutation ($input: CompleteClientOnboardingInput!) {
                completeClientOnboarding(input: $input) {
                    id
                    isOnboarded
                }
            }
        ',
        'variables' => [
            'input' => [
                'firstName' => 'Ama',
                'lastName' => 'Mensah',
                'phone' => '0241234567',
                'termsAccepted' => true,
            ],
        ],
    ]);

    $response->assertOk()->assertJsonMissingPath('errors');
    expect($user->fresh()->phone)->toBe('+233241234567');
});

it('rejects an invalid phone supplied during client onboarding', function () {
    $user = User::create([
        'email' => 'bad-phone@example.com',
        'is_verified' => true,
    ]);

    $response = $this->actingAs($user, 'sanctum')->postJson('/graphql', [
        'query' => '
            mutation ($input: CompleteClientOnboardingInput!) {
                completeClientOnboarding(input: $input) { id }
            }
        ',
        'variables' => [
            'input' => [
                'firstName' => 'Ama',
                'lastName' => 'Mensah',
                'phone' => 'not-a-phone',
                'termsAccepted' => true,
            ],
        ],
    ]);

    $response->assertOk();
    expect($response->json('errors.0.message'))->toContain('valid phone');
    // Onboarding row stays untouched on rejection - no half-completed
    // user with name set but onboarded_at unflipped.
    expect($user->fresh()->phone)->toBeNull();
});
