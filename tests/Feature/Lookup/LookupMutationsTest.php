<?php

declare(strict_types=1);

use App\Models\City;
use App\Models\DesignerProfile;
use App\Models\Specialization;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function lookupDesigner(): User
{
    $user = User::factory()->designer()->create();
    DesignerProfile::factory()->create(['user_id' => $user->id]);

    return $user;
}

// --- createSpecialization ---

it('creates a new specialization', function () {
    $user = lookupDesigner();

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
    $user = lookupDesigner();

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
    $user = lookupDesigner();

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
    $user = lookupDesigner();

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

it('rejects non-designer users from creating specializations', function () {
    $client = User::factory()->client()->create();

    $response = $this->actingAs($client, 'sanctum')->postJson('/graphql', [
        'query' => '
            mutation CreateSpecialization($name: String!) {
                createSpecialization(name: $name) { id name }
            }
        ',
        'variables' => ['name' => 'Evening Wear'],
    ]);

    $response->assertOk();
    expect($response->json('errors'))->not()->toBeEmpty();
    expect(Specialization::count())->toBe(0);
});

// --- createCity ---

it('creates a new city', function () {
    $user = lookupDesigner();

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
    $user = lookupDesigner();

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

it('deduplicates city name case-insensitively', function () {
    $user = lookupDesigner();

    City::create(['name' => 'Accra', 'country_code' => 'GH', 'is_default' => true]);

    $response = $this->actingAs($user, 'sanctum')->postJson('/graphql', [
        'query' => '
            mutation CreateCity($name: String!, $countryCode: String!) {
                createCity(name: $name, countryCode: $countryCode) { id name }
            }
        ',
        'variables' => ['name' => 'accra', 'countryCode' => 'GH'],
    ]);

    $response->assertOk()->assertJsonMissingPath('errors');
    expect(City::count())->toBe(1);
    expect(City::first()->is_default)->toBeTrue();
});

it('allows same city name in different countries', function () {
    $user = lookupDesigner();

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
    $user = lookupDesigner();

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
    $user = lookupDesigner();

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

it('rejects non-designer users from creating cities', function () {
    $client = User::factory()->client()->create();

    $response = $this->actingAs($client, 'sanctum')->postJson('/graphql', [
        'query' => '
            mutation CreateCity($name: String!, $countryCode: String!) {
                createCity(name: $name, countryCode: $countryCode) { id name }
            }
        ',
        'variables' => ['name' => 'Tema', 'countryCode' => 'GH'],
    ]);

    $response->assertOk();
    expect($response->json('errors'))->not()->toBeEmpty();
    expect(City::count())->toBe(0);
});

it('uppercases country code automatically', function () {
    $user = lookupDesigner();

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

// ─── Pending workflow (BE-NIDLO-LOOKUP-08) ───────────────────────────────

it('user-suggested specializations are marked is_pending=true', function () {
    $user = lookupDesigner();

    $this->actingAs($user, 'sanctum')->postJson('/graphql', [
        'query' => '
            mutation CreateSpecialization($name: String!) {
                createSpecialization(name: $name) { id name }
            }
        ',
        'variables' => ['name' => 'Made-To-Order Bridal'],
    ]);

    $row = \App\Models\Specialization::where('name', 'Made-To-Order Bridal')->first();
    expect($row)->not()->toBeNull();
    expect($row->is_pending)->toBeTrue();
    expect($row->is_default)->toBeFalse();
    expect($row->is_quick_filter)->toBeFalse();
});

it('user-suggested cities are marked is_pending=true', function () {
    $user = lookupDesigner();

    $this->actingAs($user, 'sanctum')->postJson('/graphql', [
        'query' => '
            mutation CreateCity($name: String!, $countryCode: String!) {
                createCity(name: $name, countryCode: $countryCode) { id name }
            }
        ',
        'variables' => ['name' => 'Bolgatanga', 'countryCode' => 'GH'],
    ]);

    $row = City::where('name', 'Bolgatanga')->first();
    expect($row)->not()->toBeNull();
    expect($row->is_pending)->toBeTrue();
    expect($row->is_default)->toBeFalse();
});

it('default seeded specializations stay is_pending=false (no backfill needed)', function () {
    $seeded = \App\Models\Specialization::create([
        'name' => 'Kaba and Slit',
        'slug' => 'kaba-and-slit',
        'is_default' => true,
        'is_quick_filter' => true,
    ]);

    // The DB-side default is `false`; refresh so the model picks it up
    // (Eloquent doesn't re-read after `create()`).
    expect($seeded->fresh()->is_pending)->toBeFalse();
});

it('the public specializations query filters out pending entries', function () {
    \App\Models\Specialization::create([
        'name' => 'Approved Style',
        'slug' => 'approved-style',
        'is_default' => true,
        'is_quick_filter' => false,
        'is_pending' => false,
    ]);
    \App\Models\Specialization::create([
        'name' => 'Pending Style',
        'slug' => 'pending-style',
        'is_default' => false,
        'is_quick_filter' => false,
        'is_pending' => true,
    ]);

    $response = $this->postJson('/graphql', [
        'query' => '{ specializations { id name } }',
    ]);

    $response->assertOk();
    $names = collect($response->json('data.specializations'))->pluck('name')->all();
    expect($names)->toContain('Approved Style');
    expect($names)->not->toContain('Pending Style');
});

it('the public cities query filters out pending entries', function () {
    City::create(['name' => 'Live City', 'country_code' => 'GH', 'is_default' => true, 'is_pending' => false]);
    City::create(['name' => 'Pending City', 'country_code' => 'GH', 'is_default' => false, 'is_pending' => true]);

    $response = $this->postJson('/graphql', [
        'query' => '{ cities(countryCode: "GH") { id name } }',
    ]);

    $response->assertOk();
    $names = collect($response->json('data.cities'))->pluck('name')->all();
    expect($names)->toContain('Live City');
    expect($names)->not->toContain('Pending City');
});
