<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function updateMyInfoMutation(): string
{
    return '
        mutation ($input: UpdateMyInfoInput!) {
            updateMyInfo(input: $input) {
                id
                city
                region
                countryCode
                locationLat
                locationLng
                addressLine
                postalCode
                formattedAddress
            }
        }
    ';
}

it('persists and returns the full location, not just city', function () {
    $user = User::factory()->create(['city' => null]);

    $response = $this->actingAs($user, 'sanctum')->postJson('/graphql', [
        'query' => updateMyInfoMutation(),
        'variables' => [
            'input' => [
                'city' => 'Accra',
                'region' => 'Greater Accra',
                'countryCode' => 'GH',
                'locationLat' => 5.6037,
                'locationLng' => -0.187,
                'addressLine' => '12 Independence Ave',
                'postalCode' => 'GA-123-4567',
                'formattedAddress' => '12 Independence Ave, Accra, Ghana',
            ],
        ],
    ]);

    $response->assertOk()->assertJsonMissingPath('errors');

    // Returned in the mutation payload (the FE relies on this for the
    // optimistic store update + ME refetch).
    $data = $response->json('data.updateMyInfo');
    expect($data['city'])->toBe('Accra');
    expect($data['region'])->toBe('Greater Accra');
    expect($data['countryCode'])->toBe('GH');
    expect((float) $data['locationLat'])->toEqual(5.6037);
    expect((float) $data['locationLng'])->toEqual(-0.187);
    expect($data['addressLine'])->toBe('12 Independence Ave');
    expect($data['postalCode'])->toBe('GA-123-4567');
    expect($data['formattedAddress'])->toBe('12 Independence Ave, Accra, Ghana');

    // Actually written to the row.
    $user->refresh();
    expect($user->city)->toBe('Accra');
    expect($user->region)->toBe('Greater Accra');
    expect($user->country_code)->toBe('GH');
    expect(round((float) $user->location_lat, 4))->toBe(5.6037);
    expect(round((float) $user->location_lng, 4))->toBe(-0.187);
    expect($user->address_line)->toBe('12 Independence Ave');
    expect($user->postal_code)->toBe('GA-123-4567');
    expect($user->formatted_address)->toBe('12 Independence Ave, Accra, Ghana');
});

it('leaves untouched fields alone when only some are sent', function () {
    $user = User::factory()->create([
        'city' => 'Accra',
        'region' => 'Greater Accra',
        'formatted_address' => '12 Independence Ave, Accra, Ghana',
    ]);

    $response = $this->actingAs($user, 'sanctum')->postJson('/graphql', [
        'query' => updateMyInfoMutation(),
        'variables' => ['input' => ['firstName' => 'Ama']],
    ]);

    $response->assertOk()->assertJsonMissingPath('errors');

    $user->refresh();
    expect($user->first_name)->toBe('Ama');
    expect($user->city)->toBe('Accra');
    expect($user->region)->toBe('Greater Accra');
    expect($user->formatted_address)->toBe('12 Independence Ave, Accra, Ghana');
});

it('refuses unauthenticated callers', function () {
    $response = $this->postJson('/graphql', [
        'query' => updateMyInfoMutation(),
        'variables' => ['input' => ['city' => 'Accra']],
    ]);

    $response->assertOk();
    expect($response->json('errors.0.message'))->toBe('Unauthenticated.');
});
