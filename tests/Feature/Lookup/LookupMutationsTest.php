<?php

declare(strict_types=1);

use App\Models\City;
use App\Models\Specialization;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

// --- createSpecialization ---

it('creates a new specialization', function () {
    $user = User::factory()->create();

    $response = $this->actingAs($user, 'sanctum')->postJson('/graphql', [
        'query' => '
            mutation CreateSpecialization($name: String!) {
                createSpecialization(name: $name) {
                    id
                    name
                    slug
                }
            }
        ',
        'variables' => ['name' => 'Bridal Accessories'],
    ]);

    $response->assertOk();
    $response->assertJsonMissingPath('errors');

    $data = $response->json('data.createSpecialization');
    expect($data['name'])->toBe('Bridal Accessories');
    expect($data['slug'])->toBe('bridal-accessories');
    expect($data['id'])->not()->toBeNull();
    expect(Specialization::count())->toBe(1);

    $spec = Specialization::first();
    expect($spec->is_default)->toBeFalse();
    expect($spec->is_quick_filter)->toBeFalse();
});

it('returns existing specialization when slug matches', function () {
    $user = User::factory()->create();

    Specialization::create([
        'name' => 'Bridal Accessories',
        'slug' => 'bridal-accessories',
        'is_default' => true,
        'is_quick_filter' => false,
    ]);

    $response = $this->actingAs($user, 'sanctum')->postJson('/graphql', [
        'query' => '
            mutation CreateSpecialization($name: String!) {
                createSpecialization(name: $name) {
                    id
                    name
                    slug
                }
            }
        ',
        'variables' => ['name' => 'bridal accessories'],
    ]);

    $response->assertOk();
    $response->assertJsonMissingPath('errors');

    $data = $response->json('data.createSpecialization');
    expect($data['name'])->toBe('Bridal Accessories');
    expect(Specialization::count())->toBe(1);

    $spec = Specialization::first();
    expect($spec->is_default)->toBeTrue();
});

it('rejects specialization name that is too short', function () {
    $user = User::factory()->create();

    $response = $this->actingAs($user, 'sanctum')->postJson('/graphql', [
        'query' => '
            mutation CreateSpecialization($name: String!) {
                createSpecialization(name: $name) {
                    id
                    name
                }
            }
        ',
        'variables' => ['name' => 'A'],
    ]);

    $response->assertOk();
    expect($response->json('errors'))->not()->toBeEmpty();
});

it('rejects specialization name that is too long', function () {
    $user = User::factory()->create();

    $response = $this->actingAs($user, 'sanctum')->postJson('/graphql', [
        'query' => '
            mutation CreateSpecialization($name: String!) {
                createSpecialization(name: $name) {
                    id
                    name
                }
            }
        ',
        'variables' => ['name' => str_repeat('A', 101)],
    ]);

    $response->assertOk();
    expect($response->json('errors'))->not()->toBeEmpty();
});

it('requires authentication to create a specialization', function () {
    $response = $this->postJson('/graphql', [
        'query' => '
            mutation CreateSpecialization($name: String!) {
                createSpecialization(name: $name) {
                    id
                    name
                }
            }
        ',
        'variables' => ['name' => 'Bridal Accessories'],
    ]);

    $response->assertOk();
    expect($response->json('errors'))->not()->toBeEmpty();
});

// --- createCity ---

it('creates a new city', function () {
    $user = User::factory()->create();

    $response = $this->actingAs($user, 'sanctum')->postJson('/graphql', [
        'query' => '
            mutation CreateCity($name: String!, $countryCode: String!) {
                createCity(name: $name, countryCode: $countryCode) {
                    id
                    name
                }
            }
        ',
        'variables' => ['name' => 'Tema', 'countryCode' => 'GH'],
    ]);

    $response->assertOk();
    $response->assertJsonMissingPath('errors');

    $data = $response->json('data.createCity');
    expect($data['name'])->toBe('Tema');
    expect($data['id'])->not()->toBeNull();
    expect(City::count())->toBe(1);

    $city = City::first();
    expect($city->country_code)->toBe('GH');
    expect($city->is_default)->toBeFalse();
});

it('returns existing city when name and country code match', function () {
    $user = User::factory()->create();

    City::create([
        'name' => 'Accra',
        'country_code' => 'GH',
        'is_default' => true,
    ]);

    $response = $this->actingAs($user, 'sanctum')->postJson('/graphql', [
        'query' => '
            mutation CreateCity($name: String!, $countryCode: String!) {
                createCity(name: $name, countryCode: $countryCode) {
                    id
                    name
                }
            }
        ',
        'variables' => ['name' => 'Accra', 'countryCode' => 'GH'],
    ]);

    $response->assertOk();
    $response->assertJsonMissingPath('errors');

    $data = $response->json('data.createCity');
    expect($data['name'])->toBe('Accra');
    expect(City::count())->toBe(1);

    $city = City::first();
    expect($city->is_default)->toBeTrue();
});

it('allows same city name in different countries', function () {
    $user = User::factory()->create();

    City::create([
        'name' => 'Accra',
        'country_code' => 'GH',
        'is_default' => true,
    ]);

    $response = $this->actingAs($user, 'sanctum')->postJson('/graphql', [
        'query' => '
            mutation CreateCity($name: String!, $countryCode: String!) {
                createCity(name: $name, countryCode: $countryCode) {
                    id
                    name
                }
            }
        ',
        'variables' => ['name' => 'Accra', 'countryCode' => 'NG'],
    ]);

    $response->assertOk();
    $response->assertJsonMissingPath('errors');

    $data = $response->json('data.createCity');
    expect($data['name'])->toBe('Accra');
    expect(City::count())->toBe(2);

    $ngCity = City::where('country_code', 'NG')->first();
    expect($ngCity)->not()->toBeNull();
    expect($ngCity->is_default)->toBeFalse();
});

it('rejects city name that is too short', function () {
    $user = User::factory()->create();

    $response = $this->actingAs($user, 'sanctum')->postJson('/graphql', [
        'query' => '
            mutation CreateCity($name: String!, $countryCode: String!) {
                createCity(name: $name, countryCode: $countryCode) {
                    id
                    name
                }
            }
        ',
        'variables' => ['name' => 'A', 'countryCode' => 'GH'],
    ]);

    $response->assertOk();
    expect($response->json('errors'))->not()->toBeEmpty();
});

it('rejects city with invalid country code', function () {
    $user = User::factory()->create();

    $response = $this->actingAs($user, 'sanctum')->postJson('/graphql', [
        'query' => '
            mutation CreateCity($name: String!, $countryCode: String!) {
                createCity(name: $name, countryCode: $countryCode) {
                    id
                    name
                }
            }
        ',
        'variables' => ['name' => 'Tema', 'countryCode' => 'X'],
    ]);

    $response->assertOk();
    expect($response->json('errors'))->not()->toBeEmpty();
});

it('requires authentication to create a city', function () {
    $response = $this->postJson('/graphql', [
        'query' => '
            mutation CreateCity($name: String!, $countryCode: String!) {
                createCity(name: $name, countryCode: $countryCode) {
                    id
                    name
                }
            }
        ',
        'variables' => ['name' => 'Tema', 'countryCode' => 'GH'],
    ]);

    $response->assertOk();
    expect($response->json('errors'))->not()->toBeEmpty();
});

it('uppercases country code automatically', function () {
    $user = User::factory()->create();

    $this->actingAs($user, 'sanctum')->postJson('/graphql', [
        'query' => '
            mutation CreateCity($name: String!, $countryCode: String!) {
                createCity(name: $name, countryCode: $countryCode) {
                    id
                    name
                }
            }
        ',
        'variables' => ['name' => 'Kumasi', 'countryCode' => 'gh'],
    ]);

    $city = City::where('name', 'Kumasi')->first();
    expect($city)->not()->toBeNull();
    expect($city->country_code)->toBe('GH');
});
