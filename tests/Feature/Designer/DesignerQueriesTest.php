<?php

declare(strict_types=1);

use App\Models\DesignerProfile;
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

it('hides paused designers by default - no acceptingOnly filter (BE-NIDLO-SEARCH-07)', function () {
    // Surfacing unavailable designers in default search is confusing UX,
    // so the server filters them out unless the client explicitly opts in.
    $accepting = User::factory()->designer()->create();
    DesignerProfile::factory()->searchable()->create([
        'user_id' => $accepting->id,
        'is_accepting_orders' => true,
    ]);

    $paused = User::factory()->designer()->create();
    DesignerProfile::factory()->searchable()->create([
        'user_id' => $paused->id,
        'is_accepting_orders' => false,
    ]);

    $response = $this->postJson('/graphql', [
        'query' => '
            query {
                designers {
                    data { id isAcceptingOrders }
                    paginatorInfo { count }
                }
            }
        ',
    ]);

    $response->assertOk();
    $response->assertJsonMissingPath('errors');
    expect($response->json('data.designers.paginatorInfo.count'))->toBe(1);
    expect($response->json('data.designers.data.0.id'))->toBe($accepting->id);
});

it('lets clients opt in to seeing paused designers via acceptingOnly: false', function () {
    User::factory()->designer()->create()->each(function ($u) {
        DesignerProfile::factory()->searchable()->create([
            'user_id' => $u->id,
            'is_accepting_orders' => true,
        ]);
    });

    $paused = User::factory()->designer()->create();
    DesignerProfile::factory()->searchable()->create([
        'user_id' => $paused->id,
        'is_accepting_orders' => false,
    ]);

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
            'input' => ['acceptingOnly' => false],
        ],
    ]);

    $response->assertOk();
    expect($response->json('data.designers.paginatorInfo.count'))->toBe(2);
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

// ─── Cursor stability + edge cases (BE-NIDLO-SEARCH-05) ──────────────────

it('cursor pagination yields no overlap between pages', function () {
    for ($i = 0; $i < 10; $i++) {
        $user = User::factory()->designer()->create();
        DesignerProfile::factory()->searchable()->create(['user_id' => $user->id]);
    }

    $page1 = $this->postJson('/graphql', [
        'query' => 'query { designers(first: 4) { data { id } paginatorInfo { endCursor } } }',
    ])->json('data.designers');

    $page2 = $this->postJson('/graphql', [
        'query' => 'query ($a: String) { designers(first: 4, after: $a) { data { id } paginatorInfo { endCursor } } }',
        'variables' => ['a' => $page1['paginatorInfo']['endCursor']],
    ])->json('data.designers');

    $ids1 = collect($page1['data'])->pluck('id')->all();
    $ids2 = collect($page2['data'])->pluck('id')->all();

    expect(array_intersect($ids1, $ids2))->toBe([]);
    expect(count($ids1) + count($ids2))->toBe(8);
});

it('keeps cursor stable when a designer is edited between page fetches', function () {
    // The cursor is base64(user.id) and the secondary order key IS user.id,
    // so a write to the designer_profiles row CAN'T move an already-yielded
    // user back into the result set.
    for ($i = 0; $i < 6; $i++) {
        $user = User::factory()->designer()->create();
        DesignerProfile::factory()->searchable()->create(['user_id' => $user->id]);
    }

    $page1 = $this->postJson('/graphql', [
        'query' => 'query { designers(first: 3) { data { id } paginatorInfo { endCursor } } }',
    ])->json('data.designers');
    $page1Ids = collect($page1['data'])->pluck('id')->all();

    // Concurrent edit: bump rating on a designer that landed on page 1.
    $editedId = $page1Ids[0];
    DesignerProfile::where('user_id', $editedId)->update(['rating_avg' => 4.95]);

    $page2 = $this->postJson('/graphql', [
        'query' => 'query ($a: String) { designers(first: 3, after: $a) { data { id } paginatorInfo { count } } }',
        'variables' => ['a' => $page1['paginatorInfo']['endCursor']],
    ])->json('data.designers');
    $page2Ids = collect($page2['data'])->pluck('id')->all();

    expect($page2Ids)->not->toContain($editedId);
    expect(array_intersect($page1Ids, $page2Ids))->toBe([]);
});

it('falls back to page 1 when the after cursor is invalid base64', function () {
    for ($i = 0; $i < 3; $i++) {
        $user = User::factory()->designer()->create();
        DesignerProfile::factory()->searchable()->create(['user_id' => $user->id]);
    }

    $response = $this->postJson('/graphql', [
        'query' => 'query ($a: String) { designers(first: 5, after: $a) { data { id } paginatorInfo { count } } }',
        // base64_decode strict mode rejects this - service is documented
        // to no-op rather than crash on garbage input.
        'variables' => ['a' => '!!!not_real_base64!!!'],
    ]);

    $response->assertOk();
    $response->assertJsonMissingPath('errors');
    expect($response->json('data.designers.paginatorInfo.count'))->toBe(3);
});

it('returns an empty page (not an error) when the cursor points past the last row', function () {
    $user = User::factory()->designer()->create();
    DesignerProfile::factory()->searchable()->create(['user_id' => $user->id]);

    // A cursor that decodes to a valid UUID but is greater than every user.
    $beyond = base64_encode('ffffffff-ffff-ffff-ffff-ffffffffffff');

    $response = $this->postJson('/graphql', [
        'query' => 'query ($a: String) { designers(first: 5, after: $a) { data { id } paginatorInfo { count hasMorePages } } }',
        'variables' => ['a' => $beyond],
    ]);

    $response->assertOk();
    expect($response->json('data.designers.data'))->toHaveCount(0);
    expect($response->json('data.designers.paginatorInfo.hasMorePages'))->toBeFalse();
});

it('filters designers by specializations without PDO error', function () {
    $ankara = User::factory()->designer()->create();
    DesignerProfile::factory()->searchable()->create([
        'user_id' => $ankara->id,
        'specializations' => ['ankara-styles', 'casual-wear'],
    ]);

    $kaba = User::factory()->designer()->create();
    DesignerProfile::factory()->searchable()->create([
        'user_id' => $kaba->id,
        'specializations' => ['kaba-and-slit'],
    ]);

    $response = $this->postJson('/graphql', [
        'query' => '
            query ($input: SearchDesignersInput) {
                designers(input: $input) {
                    data { id specializations }
                    paginatorInfo { count }
                }
            }
        ',
        'variables' => [
            'input' => ['specializations' => ['ankara-styles']],
        ],
    ]);

    $response->assertOk();
    $response->assertJsonMissingPath('errors');
    expect($response->json('data.designers.paginatorInfo.count'))->toBe(1);
    expect($response->json('data.designers.data.0.id'))->toBe($ankara->id);
});

it('returns all designers when specializations filter overlaps multiple', function () {
    $user1 = User::factory()->designer()->create();
    DesignerProfile::factory()->searchable()->create([
        'user_id' => $user1->id,
        'specializations' => ['ankara-styles'],
    ]);

    $user2 = User::factory()->designer()->create();
    DesignerProfile::factory()->searchable()->create([
        'user_id' => $user2->id,
        'specializations' => ['kaba-and-slit', 'wedding-dress'],
    ]);

    $response = $this->postJson('/graphql', [
        'query' => '
            query ($input: SearchDesignersInput) {
                designers(input: $input) {
                    data { id }
                    paginatorInfo { count }
                }
            }
        ',
        'variables' => [
            'input' => ['specializations' => ['ankara-styles', 'wedding-dress']],
        ],
    ]);

    $response->assertOk();
    $response->assertJsonMissingPath('errors');
    expect($response->json('data.designers.paginatorInfo.count'))->toBe(2);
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

// --- Nearby ordering: studio (workshop_lat/lng) takes precedence ---

it('orders designers by studio location when sorting by distance, with personal-location fallback', function () {
    // Probe point: Accra centre.
    $probeLat = 5.6037;
    $probeLng = -0.1870;

    // Designer A: studio pinned ~within Accra; personal location ~Cape Coast (far).
    // Studio should win, putting A nearest.
    $userA = User::factory()->designer()->create([
        'first_name' => 'Studio',
        'last_name' => 'Near',
        'location_lat' => 5.1054,   // Cape Coast - far from probe
        'location_lng' => -1.2466,
    ]);
    DesignerProfile::factory()->searchable()->create([
        'user_id' => $userA->id,
        'workshop_lat' => 5.6100,   // ~0.7 km from probe
        'workshop_lng' => -0.1850,
    ]);

    // Designer B: no studio pinned; personal location ~Kumasi (very far).
    // Falls back to personal - should be ordered after A.
    $userB = User::factory()->designer()->create([
        'first_name' => 'Personal',
        'last_name' => 'Far',
        'location_lat' => 6.6885,   // Kumasi
        'location_lng' => -1.6244,
    ]);
    DesignerProfile::factory()->searchable()->create([
        'user_id' => $userB->id,
        'workshop_lat' => null,
        'workshop_lng' => null,
    ]);

    $response = $this->postJson('/graphql', [
        'query' => '
            query ($input: SearchDesignersInput) {
                designers(input: $input) {
                    data { id firstName }
                    paginatorInfo { count }
                }
            }
        ',
        'variables' => [
            'input' => [
                'sortBy' => 'distance',
                'lat' => $probeLat,
                'lng' => $probeLng,
            ],
        ],
    ]);

    $response->assertOk();
    $response->assertJsonMissingPath('errors');
    expect($response->json('data.designers.paginatorInfo.count'))->toBe(2);
    expect($response->json('data.designers.data.0.firstName'))->toBe('Studio');
    expect($response->json('data.designers.data.1.firstName'))->toBe('Personal');
});

it('still returns designers when neither studio nor personal location is set', function () {
    // Edge case: no coordinates anywhere. Designer should still come back,
    // just at the bottom (treated as distance from (0,0)).
    $probeLat = 5.6037;
    $probeLng = -0.1870;

    $userA = User::factory()->designer()->create([
        'first_name' => 'Pinned',
        'location_lat' => 5.6100,
        'location_lng' => -0.1850,
    ]);
    DesignerProfile::factory()->searchable()->create([
        'user_id' => $userA->id,
        'workshop_lat' => 5.6050,
        'workshop_lng' => -0.1860,
    ]);

    $userB = User::factory()->designer()->create([
        'first_name' => 'Unlocated',
        'location_lat' => null,
        'location_lng' => null,
    ]);
    DesignerProfile::factory()->searchable()->create([
        'user_id' => $userB->id,
        'workshop_lat' => null,
        'workshop_lng' => null,
    ]);

    $response = $this->postJson('/graphql', [
        'query' => '
            query ($input: SearchDesignersInput) {
                designers(input: $input) {
                    data { id firstName }
                    paginatorInfo { count }
                }
            }
        ',
        'variables' => [
            'input' => [
                'sortBy' => 'distance',
                'lat' => $probeLat,
                'lng' => $probeLng,
            ],
        ],
    ]);

    $response->assertOk();
    $response->assertJsonMissingPath('errors');
    expect($response->json('data.designers.paginatorInfo.count'))->toBe(2);
    expect($response->json('data.designers.data.0.firstName'))->toBe('Pinned');
});

it('exposes workshop fields on the DesignerProfile type when the designer opts in', function () {
    $user = User::factory()->designer()->create(['first_name' => 'Kofi']);
    $profile = DesignerProfile::factory()->searchable()->create([
        'user_id' => $user->id,
        'workshop_name' => 'Kofi Atelier',
        'workshop_address' => '12 Independence Ave, Accra',
        'workshop_lat' => 5.6050,
        'workshop_lng' => -0.1860,
        // Workshop is private-by-default (privacy-first). This test
        // verifies the GraphQL type still exposes the fields once the
        // designer makes the studio public.
        'public_visibility' => ['workshop' => true],
    ]);

    $response = $this->postJson('/graphql', [
        'query' => '
            query ($slug: String!) {
                designer(slug: $slug) {
                    designerProfile {
                        workshopName
                        workshopAddress
                        workshopLat
                        workshopLng
                    }
                }
            }
        ',
        'variables' => ['slug' => $profile->slug],
    ]);

    $response->assertOk();
    $response->assertJsonMissingPath('errors');
    $payload = $response->json('data.designer.designerProfile');
    expect($payload['workshopName'])->toBe('Kofi Atelier');
    expect($payload['workshopAddress'])->toBe('12 Independence Ave, Accra');
    expect($payload['workshopLat'])->toEqualWithDelta(5.6050, 0.0001);
    expect($payload['workshopLng'])->toEqualWithDelta(-0.1860, 0.0001);
});
