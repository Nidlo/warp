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
    // Email is added through the verified contact flow, never here.
    expect($data['email'])->toBeNull()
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

it('ignores a phone supplied during onboarding: contacts are added only once verified', function () {
    $user = User::create([
        'email' => 'email-signup@example.com',
        'is_verified' => true,
    ]);

    $response = $this->actingAs($user, 'sanctum')->postJson('/graphql', [
        'query' => '
            mutation ($input: CompleteClientOnboardingInput!) {
                completeClientOnboarding(input: $input) { id isOnboarded }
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
    expect($user->fresh()->phone)->toBeNull()
        ->and($response->json('data.completeClientOnboarding.isOnboarded'))->toBeTrue();
});
