<?php

declare(strict_types=1);

use App\Models\DesignerProfile;
use App\Models\User;
use App\Services\Media\ImageKitService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;

uses(RefreshDatabase::class);

function createDesignerWithProfile(array $userAttrs = [], array $profileAttrs = []): array
{
    $user = User::factory()->designer()->create($userAttrs);
    $profile = DesignerProfile::factory()->create(array_merge(['user_id' => $user->id], $profileAttrs));

    return [$user, $profile];
}

// --- UpdateProfile Mutation ---

it('updates designer profile bio and specializations', function () {
    [$user, $profile] = createDesignerWithProfile();

    $response = $this->actingAs($user, 'sanctum')->postJson('/graphql', [
        'query' => '
            mutation ($input: UpdateProfileInput!) {
                updateProfile(input: $input) {
                    bio
                    specializations
                }
            }
        ',
        'variables' => [
            'input' => [
                'bio' => 'Expert tailor in Accra with 10 years experience.',
                'specializations' => ['kaba-and-slit', 'wedding-dress'],
            ],
        ],
    ]);

    $response->assertOk();
    $response->assertJsonMissingPath('errors');
    expect($response->json('data.updateProfile.bio'))->toBe('Expert tailor in Accra with 10 years experience.');

    // Verify via DB since JSON scalar returns encoded string
    $profile->refresh();
    expect($profile->specializations)->toBe(['kaba-and-slit', 'wedding-dress']);
});

it('updates designer pricing range', function () {
    [$user, $profile] = createDesignerWithProfile();

    $response = $this->actingAs($user, 'sanctum')->postJson('/graphql', [
        'query' => '
            mutation ($input: UpdateProfileInput!) {
                updateProfile(input: $input) {
                    pricingMin
                    pricingMax
                }
            }
        ',
        'variables' => [
            'input' => [
                'pricingMin' => 15000,
                'pricingMax' => 80000,
            ],
        ],
    ]);

    $response->assertOk();
    $response->assertJsonMissingPath('errors');
    expect($response->json('data.updateProfile.pricingMin'))->toBe(15000);
    expect($response->json('data.updateProfile.pricingMax'))->toBe(80000);
});

it('rejects pricing where min exceeds max', function () {
    [$user, $profile] = createDesignerWithProfile();

    $response = $this->actingAs($user, 'sanctum')->postJson('/graphql', [
        'query' => '
            mutation ($input: UpdateProfileInput!) {
                updateProfile(input: $input) {
                    pricingMin
                    pricingMax
                }
            }
        ',
        'variables' => [
            'input' => [
                'pricingMin' => 80000,
                'pricingMax' => 15000,
            ],
        ],
    ]);

    $response->assertOk();
    expect($response->json('errors'))->not()->toBeEmpty();
});

it('updates user-level fields (names, city, location) via updateProfile', function () {
    [$user, $profile] = createDesignerWithProfile();

    $response = $this->actingAs($user, 'sanctum')->postJson('/graphql', [
        'query' => '
            mutation ($input: UpdateProfileInput!) {
                updateProfile(input: $input) {
                    id
                    displayName
                }
            }
        ',
        'variables' => [
            'input' => [
                'firstName' => 'Kofi',
                'lastName' => 'Mensah',
                'displayName' => 'Kofi Designs',
                'city' => 'Kumasi',
                'locationLat' => 6.6884,
                'locationLng' => -1.6244,
            ],
        ],
    ]);

    $response->assertOk();
    $response->assertJsonMissingPath('errors');

    $user->refresh();
    expect($user->first_name)->toBe('Kofi');
    expect($user->last_name)->toBe('Mensah');
    expect($user->city)->toBe('Kumasi');
    expect(round((float) $user->location_lat, 4))->toBe(6.6884);
    expect(round((float) $user->location_lng, 4))->toBe(-1.6244);

    $profile->refresh();
    expect($profile->display_name)->toBe('Kofi Designs');
});

it('recalculates completeness after profile update', function () {
    [$user, $profile] = createDesignerWithProfile(
        ['avatar_url' => 'https://example.com/avatar.jpg', 'city' => 'Accra'],
        ['bio' => null, 'specializations' => null, 'pricing_min' => null, 'pricing_max' => null, 'profile_completeness' => 0],
    );

    $response = $this->actingAs($user, 'sanctum')->postJson('/graphql', [
        'query' => '
            mutation ($input: UpdateProfileInput!) {
                updateProfile(input: $input) {
                    profileCompleteness
                }
            }
        ',
        'variables' => [
            'input' => [
                'bio' => 'I specialize in traditional garments.',
                'specializations' => ['kaba-and-slit'],
                'pricingMin' => 5000,
                'pricingMax' => 20000,
            ],
        ],
    ]);

    $response->assertOk();
    $response->assertJsonMissingPath('errors');
    // avatar(10) + bio(15) + specializations(15) + pricing(15) + city(10) = 65
    expect($response->json('data.updateProfile.profileCompleteness'))->toBe(65);
});

it('rejects profile update from non-designer', function () {
    $user = User::factory()->client()->create();

    $response = $this->actingAs($user, 'sanctum')->postJson('/graphql', [
        'query' => '
            mutation ($input: UpdateProfileInput!) {
                updateProfile(input: $input) {
                    bio
                }
            }
        ',
        'variables' => [
            'input' => ['bio' => 'I am a client.'],
        ],
    ]);

    $response->assertOk();
    expect($response->json('errors'))->not()->toBeEmpty();
});

it('rejects profile update from unauthenticated user', function () {
    $response = $this->postJson('/graphql', [
        'query' => '
            mutation ($input: UpdateProfileInput!) {
                updateProfile(input: $input) {
                    bio
                }
            }
        ',
        'variables' => [
            'input' => ['bio' => 'Nope.'],
        ],
    ]);

    $response->assertOk();
    expect($response->json('errors'))->not()->toBeEmpty();
});

// --- UpdateAvatar Mutation ---

it('updates user avatar via file upload', function () {
    [$user, $profile] = createDesignerWithProfile();

    $mock = Mockery::mock(ImageKitService::class);
    $mock->shouldReceive('upload')
        ->once()
        ->andReturn([
            'url' => 'https://ik.imagekit.io/snad/nidlo/testing/avatars/test.jpg',
            'thumbnail_url' => 'https://ik.imagekit.io/snad/tr:w-300,h-300,c-maintain_ratio,fo-auto/nidlo/testing/avatars/test.jpg',
            'public_id' => 'avatar_file_id_123',
            'tags' => [],
        ]);
    $this->app->instance(ImageKitService::class, $mock);

    $file = UploadedFile::fake()->image('avatar.jpg', 800, 800);

    $response = $this->actingAs($user, 'sanctum')->call(
        'POST',
        '/graphql',
        [
            'operations' => json_encode([
                'query' => '
                    mutation ($file: Upload!) {
                        updateAvatar(file: $file) {
                            avatarUrl
                        }
                    }
                ',
                'variables' => ['file' => null],
            ]),
            'map' => json_encode(['0' => ['variables.file']]),
        ],
        [],
        ['0' => $file],
        ['CONTENT_TYPE' => 'multipart/form-data'],
    );

    $response->assertOk();
    $response->assertJsonMissingPath('errors');
    expect($response->json('data.updateAvatar.avatarUrl'))
        ->toBe('https://ik.imagekit.io/snad/nidlo/testing/avatars/test.jpg');
});

// --- Portfolio Mutations ---

it('adds a portfolio image via file upload', function () {
    [$user, $profile] = createDesignerWithProfile([], ['portfolio_images' => null]);

    $mock = Mockery::mock(ImageKitService::class);
    $mock->shouldReceive('upload')
        ->once()
        ->andReturn([
            'url' => 'https://ik.imagekit.io/snad/nidlo/testing/portfolio/img1.jpg',
            'thumbnail_url' => 'https://ik.imagekit.io/snad/tr:w-300,h-300,c-maintain_ratio,fo-auto/nidlo/testing/portfolio/img1.jpg',
            'public_id' => 'portfolio_file_id_img1',
            'tags' => [],
        ]);
    $this->app->instance(ImageKitService::class, $mock);

    $file = UploadedFile::fake()->image('portfolio.jpg', 1200, 800);

    $response = $this->actingAs($user, 'sanctum')->call(
        'POST',
        '/graphql',
        [
            'operations' => json_encode([
                'query' => '
                    mutation ($file: Upload!, $caption: String) {
                        addPortfolioImage(file: $file, caption: $caption) {
                            id
                        }
                    }
                ',
                'variables' => ['file' => null, 'caption' => 'My first design'],
            ]),
            'map' => json_encode(['0' => ['variables.file']]),
        ],
        [],
        ['0' => $file],
        ['CONTENT_TYPE' => 'multipart/form-data'],
    );

    $response->assertOk();
    $response->assertJsonMissingPath('errors');

    $profile->refresh();
    $images = $profile->portfolio_images;
    expect($images)->toHaveCount(1);
    expect($images[0]['url'])->toBe('https://ik.imagekit.io/snad/nidlo/testing/portfolio/img1.jpg');
    expect($images[0]['public_id'])->toBe('portfolio_file_id_img1');
    expect($images[0]['tags'])->toBe([]);
    expect($images[0]['caption'])->toBe('My first design');
});

it('removes a portfolio image by index and cleans up ImageKit', function () {
    [$user, $profile] = createDesignerWithProfile([], [
        'portfolio_images' => [
            ['url' => 'https://ik.imagekit.io/snad/nidlo/testing/portfolio/1.jpg', 'thumbnail_url' => 'https://ik.imagekit.io/snad/tr:w-300/1.jpg', 'public_id' => 'file_id_1', 'tags' => [], 'caption' => 'A', 'order' => 0],
            ['url' => 'https://ik.imagekit.io/snad/nidlo/testing/portfolio/2.jpg', 'thumbnail_url' => 'https://ik.imagekit.io/snad/tr:w-300/2.jpg', 'public_id' => 'file_id_2', 'tags' => [], 'caption' => 'B', 'order' => 1],
            ['url' => 'https://ik.imagekit.io/snad/nidlo/testing/portfolio/3.jpg', 'thumbnail_url' => 'https://ik.imagekit.io/snad/tr:w-300/3.jpg', 'public_id' => 'file_id_3', 'tags' => [], 'caption' => 'C', 'order' => 2],
        ],
    ]);

    $mock = Mockery::mock(ImageKitService::class);
    $mock->shouldReceive('delete')
        ->once()
        ->with('file_id_2')
        ->andReturn(true);
    $this->app->instance(ImageKitService::class, $mock);

    $response = $this->actingAs($user, 'sanctum')->postJson('/graphql', [
        'query' => '
            mutation ($index: Int!) {
                removePortfolioImage(index: $index) {
                    id
                }
            }
        ',
        'variables' => ['index' => 1],
    ]);

    $response->assertOk();
    $response->assertJsonMissingPath('errors');

    $profile->refresh();
    $images = $profile->portfolio_images;
    expect($images)->toHaveCount(2);
    expect($images[0]['caption'])->toBe('A');
    expect($images[1]['caption'])->toBe('C');
    expect($images[0]['order'])->toBe(0);
    expect($images[1]['order'])->toBe(1);
});

it('rejects removing portfolio image with invalid index', function () {
    [$user, $profile] = createDesignerWithProfile([], [
        'portfolio_images' => [
            ['url' => 'https://test/1.jpg', 'thumbnail_url' => 'https://test/1t.jpg', 'caption' => 'A', 'order' => 0],
        ],
    ]);

    $response = $this->actingAs($user, 'sanctum')->postJson('/graphql', [
        'query' => '
            mutation ($index: Int!) {
                removePortfolioImage(index: $index) {
                    portfolioImages
                }
            }
        ',
        'variables' => ['index' => 5],
    ]);

    $response->assertOk();
    expect($response->json('errors'))->not()->toBeEmpty();
});

it('reorders portfolio images', function () {
    [$user, $profile] = createDesignerWithProfile([], [
        'portfolio_images' => [
            ['url' => 'https://test/1.jpg', 'thumbnail_url' => 'https://test/1t.jpg', 'caption' => 'A', 'order' => 0],
            ['url' => 'https://test/2.jpg', 'thumbnail_url' => 'https://test/2t.jpg', 'caption' => 'B', 'order' => 1],
            ['url' => 'https://test/3.jpg', 'thumbnail_url' => 'https://test/3t.jpg', 'caption' => 'C', 'order' => 2],
        ],
    ]);

    // Move C to front: [C, A, B] = old indices [2, 0, 1]
    $response = $this->actingAs($user, 'sanctum')->postJson('/graphql', [
        'query' => '
            mutation ($order: [Int!]!) {
                reorderPortfolioImages(order: $order) {
                    id
                }
            }
        ',
        'variables' => ['order' => [2, 0, 1]],
    ]);

    $response->assertOk();
    $response->assertJsonMissingPath('errors');

    $profile->refresh();
    $images = $profile->portfolio_images;
    expect($images[0]['caption'])->toBe('C');
    expect($images[1]['caption'])->toBe('A');
    expect($images[2]['caption'])->toBe('B');
});
