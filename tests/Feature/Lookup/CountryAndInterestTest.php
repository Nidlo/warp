<?php

declare(strict_types=1);

use App\Models\Country;
use App\Models\FashionInterest;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('returns active countries', function () {
    Country::create([
        'name' => 'Ghana', 'iso2' => 'GH', 'iso3' => 'GHA',
        'phone_code' => '233', 'is_active' => true,
    ]);
    Country::create([
        'name' => 'United States', 'iso2' => 'US', 'iso3' => 'USA',
        'phone_code' => '1', 'is_active' => false,
    ]);

    $response = $this->postJson('/graphql', [
        'query' => '
            query {
                countries(activeOnly: true) {
                    name
                    iso2
                    phoneCode
                    isActive
                }
            }
        ',
    ]);

    $response->assertOk();
    $response->assertJsonMissingPath('errors');
    $countries = $response->json('data.countries');
    expect($countries)->toHaveCount(1)
        ->and($countries[0]['name'])->toBe('Ghana')
        ->and($countries[0]['phoneCode'])->toBe('233')
        ->and($countries[0]['isActive'])->toBeTrue();
});

it('returns all countries when activeOnly is false', function () {
    Country::create([
        'name' => 'Ghana', 'iso2' => 'GH', 'iso3' => 'GHA',
        'phone_code' => '233', 'is_active' => true,
    ]);
    Country::create([
        'name' => 'United States', 'iso2' => 'US', 'iso3' => 'USA',
        'phone_code' => '1', 'is_active' => false,
    ]);

    $response = $this->postJson('/graphql', [
        'query' => '
            query {
                countries(activeOnly: false) {
                    name
                    iso2
                }
            }
        ',
    ]);

    $response->assertOk();
    expect($response->json('data.countries'))->toHaveCount(2);
});

it('returns fashion interests', function () {
    FashionInterest::create(['name' => 'Casual Wear', 'slug' => 'casual-wear', 'category' => 'style', 'is_default' => true]);
    FashionInterest::create(['name' => 'Wedding', 'slug' => 'wedding', 'category' => 'occasion', 'is_default' => true]);

    $response = $this->postJson('/graphql', [
        'query' => '
            query {
                fashionInterests {
                    name
                    slug
                    category
                    isDefault
                }
            }
        ',
    ]);

    $response->assertOk();
    $response->assertJsonMissingPath('errors');
    $interests = $response->json('data.fashionInterests');
    expect($interests)->toHaveCount(2);
});

it('filters fashion interests by category', function () {
    FashionInterest::create(['name' => 'Casual Wear', 'slug' => 'casual-wear', 'category' => 'style', 'is_default' => true]);
    FashionInterest::create(['name' => 'Wedding', 'slug' => 'wedding', 'category' => 'occasion', 'is_default' => true]);

    $response = $this->postJson('/graphql', [
        'query' => '
            query {
                fashionInterests(category: "style") {
                    name
                    category
                }
            }
        ',
    ]);

    $response->assertOk();
    $interests = $response->json('data.fashionInterests');
    expect($interests)->toHaveCount(1)
        ->and($interests[0]['name'])->toBe('Casual Wear');
});
