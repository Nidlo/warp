<?php

declare(strict_types=1);

use App\Models\City;
use App\Models\DesignerProfile;
use App\Models\Specialization;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    // Seed specializations and cities for lookup queries
    $this->seed(\Database\Seeders\SpecializationSeeder::class);
    $this->seed(\Database\Seeders\CitySeeder::class);
});

// --- Specializations Query ---

it('returns all specializations', function () {
    $response = $this->postJson('/graphql', [
        'query' => '
            query {
                specializations {
                    id
                    name
                    slug
                    isQuickFilter
                }
            }
        ',
    ]);

    $response->assertOk();
    $response->assertJsonMissingPath('errors');
    $specs = $response->json('data.specializations');
    expect($specs)->not()->toBeEmpty();
    expect(count($specs))->toBe(18);

    // Verify quick filter flags exist
    $quickFilters = collect($specs)->where('isQuickFilter', true);
    expect($quickFilters->count())->toBe(7);
});

// --- Cities Query ---

it('returns all cities for Ghana', function () {
    $response = $this->postJson('/graphql', [
        'query' => '
            query ($countryCode: String) {
                cities(countryCode: $countryCode) {
                    id
                    name
                    countryCode
                }
            }
        ',
        'variables' => ['countryCode' => 'GH'],
    ]);

    $response->assertOk();
    $response->assertJsonMissingPath('errors');
    $cities = $response->json('data.cities');
    expect($cities)->not()->toBeEmpty();
    expect(collect($cities)->pluck('name')->toArray())->toContain('Accra');
});

it('returns all cities when no country code provided', function () {
    $response = $this->postJson('/graphql', [
        'query' => '
            query {
                cities {
                    id
                    name
                    countryCode
                }
            }
        ',
    ]);

    $response->assertOk();
    $response->assertJsonMissingPath('errors');
    expect($response->json('data.cities'))->not()->toBeEmpty();
});

// --- Designer Search Query ---

it('returns searchable designers', function () {
    // Create 3 searchable designers (completeness >= 70)
    for ($i = 0; $i < 3; $i++) {
        $user = User::factory()->designer()->create(['city' => 'Accra']);
        DesignerProfile::factory()->searchable()->create(['user_id' => $user->id]);
    }

    // Create 1 non-searchable designer (completeness < 70)
    $hidden = User::factory()->designer()->create();
    DesignerProfile::factory()->notSearchable()->create(['user_id' => $hidden->id]);

    $response = $this->postJson('/graphql', [
        'query' => '
            query {
                designers {
                    data {
                        id
                        firstName
                        city
                        ratingAvg
                        isAcceptingOrders
                    }
                    paginatorInfo {
                        count
                        hasMorePages
                        endCursor
                    }
                }
            }
        ',
    ]);

    $response->assertOk();
    $response->assertJsonMissingPath('errors');
    expect($response->json('data.designers.data'))->toHaveCount(3);
    expect($response->json('data.designers.paginatorInfo.count'))->toBe(3);
    expect($response->json('data.designers.paginatorInfo.hasMorePages'))->toBeFalse();
});

it('filters designers by city', function () {
    $accra = User::factory()->designer()->create(['city' => 'Accra']);
    DesignerProfile::factory()->searchable()->create(['user_id' => $accra->id]);

    $kumasi = User::factory()->designer()->create(['city' => 'Kumasi']);
    DesignerProfile::factory()->searchable()->create(['user_id' => $kumasi->id]);

    $response = $this->postJson('/graphql', [
        'query' => '
            query ($input: SearchDesignersInput) {
                designers(input: $input) {
                    data {
                        id
                        city
                    }
                    paginatorInfo { count }
                }
            }
        ',
        'variables' => [
            'input' => ['city' => 'Accra'],
        ],
    ]);

    $response->assertOk();
    $response->assertJsonMissingPath('errors');
    expect($response->json('data.designers.paginatorInfo.count'))->toBe(1);
    expect($response->json('data.designers.data.0.city'))->toBe('Accra');
});

it('filters designers by text search', function () {
    $user1 = User::factory()->designer()->create(['first_name' => 'Kofi', 'last_name' => 'Wedding']);
    DesignerProfile::factory()->searchable()->create(['user_id' => $user1->id, 'bio' => 'Specialist in kente cloth.']);

    $user2 = User::factory()->designer()->create(['first_name' => 'Ama', 'last_name' => 'Casual']);
    DesignerProfile::factory()->searchable()->create(['user_id' => $user2->id, 'bio' => 'Modern casual wear.']);

    $response = $this->postJson('/graphql', [
        'query' => '
            query ($input: SearchDesignersInput) {
                designers(input: $input) {
                    data { id firstName lastName }
                    paginatorInfo { count }
                }
            }
        ',
        'variables' => [
            'input' => ['query' => 'Wedding'],
        ],
    ]);

    $response->assertOk();
    $response->assertJsonMissingPath('errors');
    expect($response->json('data.designers.paginatorInfo.count'))->toBe(1);
    expect($response->json('data.designers.data.0.lastName'))->toBe('Wedding');
});

it('filters designers by price range', function () {
    $cheap = User::factory()->designer()->create();
    DesignerProfile::factory()->searchable()->create([
        'user_id' => $cheap->id,
        'pricing_min' => 5000,
        'pricing_max' => 15000,
    ]);

    $expensive = User::factory()->designer()->create();
    DesignerProfile::factory()->searchable()->create([
        'user_id' => $expensive->id,
        'pricing_min' => 50000,
        'pricing_max' => 150000,
    ]);

    // Looking for designers between 10000-20000 pesewas
    $response = $this->postJson('/graphql', [
        'query' => '
            query ($input: SearchDesignersInput) {
                designers(input: $input) {
                    data { id pricingMin pricingMax }
                    paginatorInfo { count }
                }
            }
        ',
        'variables' => [
            'input' => ['priceMin' => 10000, 'priceMax' => 20000],
        ],
    ]);

    $response->assertOk();
    $response->assertJsonMissingPath('errors');
    // Only the cheap designer overlaps with [10000, 20000]
    expect($response->json('data.designers.paginatorInfo.count'))->toBe(1);
});

it('filters designers by minimum rating', function () {
    $highRated = User::factory()->designer()->create();
    DesignerProfile::factory()->searchable()->withRating(4.5, 20)->create(['user_id' => $highRated->id]);

    $lowRated = User::factory()->designer()->create();
    DesignerProfile::factory()->searchable()->withRating(2.0, 5)->create(['user_id' => $lowRated->id]);

    $response = $this->postJson('/graphql', [
        'query' => '
            query ($input: SearchDesignersInput) {
                designers(input: $input) {
                    data { id ratingAvg }
                    paginatorInfo { count }
                }
            }
        ',
        'variables' => [
            'input' => ['minRating' => 4.0],
        ],
    ]);

    $response->assertOk();
    $response->assertJsonMissingPath('errors');
    expect($response->json('data.designers.paginatorInfo.count'))->toBe(1);
});

it('filters designers by accepting orders only', function () {
    $accepting = User::factory()->designer()->create();
    DesignerProfile::factory()->searchable()->create(['user_id' => $accepting->id, 'is_accepting_orders' => true]);

    $notAccepting = User::factory()->designer()->create();
    DesignerProfile::factory()->searchable()->create(['user_id' => $notAccepting->id, 'is_accepting_orders' => false]);

    $response = $this->postJson('/graphql', [
        'query' => '
            query ($input: SearchDesignersInput) {
                designers(input: $input) {
                    data { id isAcceptingOrders }
                    paginatorInfo { count }
                }
            }
        ',
        'variables' => [
            'input' => ['acceptingOnly' => true],
        ],
    ]);

    $response->assertOk();
    $response->assertJsonMissingPath('errors');
    expect($response->json('data.designers.paginatorInfo.count'))->toBe(1);
    expect($response->json('data.designers.data.0.isAcceptingOrders'))->toBeTrue();
});

it('paginates with cursor-based pagination', function () {
    // Create 5 searchable designers
    for ($i = 0; $i < 5; $i++) {
        $user = User::factory()->designer()->create();
        DesignerProfile::factory()->searchable()->create(['user_id' => $user->id]);
    }

    // First page: 3 items
    $response = $this->postJson('/graphql', [
        'query' => '
            query {
                designers(first: 3) {
                    data { id }
                    paginatorInfo {
                        count
                        hasMorePages
                        endCursor
                    }
                }
            }
        ',
    ]);

    $response->assertOk();
    expect($response->json('data.designers.data'))->toHaveCount(3);
    expect($response->json('data.designers.paginatorInfo.hasMorePages'))->toBeTrue();
    $cursor = $response->json('data.designers.paginatorInfo.endCursor');
    expect($cursor)->not()->toBeNull();

    // Second page: remaining items
    $response2 = $this->postJson('/graphql', [
        'query' => '
            query ($after: String) {
                designers(first: 3, after: $after) {
                    data { id }
                    paginatorInfo {
                        count
                        hasMorePages
                    }
                }
            }
        ',
        'variables' => ['after' => $cursor],
    ]);

    $response2->assertOk();
    expect($response2->json('data.designers.data'))->toHaveCount(2);
    expect($response2->json('data.designers.paginatorInfo.hasMorePages'))->toBeFalse();
});

// --- Single Designer Query ---

it('returns a single designer by slug', function () {
    $user = User::factory()->designer()->create(['first_name' => 'Kofi', 'last_name' => 'Mensah']);
    $profile = DesignerProfile::factory()->complete()->create([
        'user_id' => $user->id,
        'display_name' => 'Kofi Designs',
    ]);

    $response = $this->postJson('/graphql', [
        'query' => '
            query ($slug: String!) {
                designer(slug: $slug) {
                    id
                    firstName
                    lastName
                    fullName
                    designerProfile {
                        displayName
                        slug
                        bio
                        specializations
                        pricingMin
                        pricingMax
                        portfolioImages
                        isAcceptingOrders
                        profileCompleteness
                    }
                }
            }
        ',
        'variables' => ['slug' => $profile->slug],
    ]);

    $response->assertOk();
    $response->assertJsonMissingPath('errors');
    expect($response->json('data.designer.firstName'))->toBe('Kofi');
    expect($response->json('data.designer.designerProfile'))->not()->toBeNull();
    expect($response->json('data.designer.designerProfile.bio'))->not()->toBeNull();
});

it('returns null for non-existent designer slug', function () {
    $response = $this->postJson('/graphql', [
        'query' => '
            query ($slug: String!) {
                designer(slug: $slug) {
                    id
                    firstName
                }
            }
        ',
        'variables' => ['slug' => 'non-existent-designer'],
    ]);

    $response->assertOk();
    $response->assertJsonMissingPath('errors');
    expect($response->json('data.designer'))->toBeNull();
});
