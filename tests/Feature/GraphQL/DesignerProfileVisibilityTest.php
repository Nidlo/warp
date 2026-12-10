<?php

declare(strict_types=1);

use App\Models\DesignerInvitation;
use App\Models\DesignerProfile;
use App\Models\User;
use App\Services\Auth\AuthService;
use App\Services\Profile\ProfileService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

function makeVisibilityDesigner(array $profileAttrs = [], array $userAttrs = []): User
{
    $user = User::factory()->designer()->create($userAttrs);
    DesignerProfile::factory()->create(array_merge(['user_id' => $user->id], $profileAttrs));

    return $user->refresh();
}

// ── Slug + UUID resolution ─────────────────────────────────────────

it('becomeDesigner gives the profile a non-null slug even with no name', function () {
    $user = User::factory()->create(['first_name' => null, 'last_name' => null]);

    app(AuthService::class)->becomeDesigner($user, DesignerInvitation::issue(null)['code']);

    $slug = $user->refresh()->designerProfile->slug;
    expect($slug)->not->toBeNull();
    expect($slug)->toStartWith('designer-');
});

it('slug prefers the personal name when present', function () {
    $user = User::factory()->create(['first_name' => 'Ama', 'last_name' => 'Boateng']);

    app(AuthService::class)->becomeDesigner($user, DesignerInvitation::issue(null)['code']);

    expect($user->refresh()->designerProfile->slug)->toBe('ama-boateng');
});

it('resolves a designer by slug', function () {
    $user = makeVisibilityDesigner(['display_name' => 'Studio JS']);

    $resolved = app(ProfileService::class)->getDesignerBySlug('studio-js');

    expect($resolved?->id)->toBe($user->id);
});

it('keeps a clean slug for the first same-name designer and a short random token for collisions (never sequential -1/-2)', function () {
    $slugs = [];
    foreach (range(1, 4) as $i) {
        $u = App\Models\User::factory()->create();
        $slugs[] = DesignerProfile::factory()
            ->create(['user_id' => $u->id, 'display_name' => 'FD'])
            ->slug;
    }

    // First/only one keeps the clean slug.
    expect($slugs[0])->toBe('fd');

    // Collisions are `fd-<4 hex chars>` - a fixed-width random token, so
    // they're unguessable and reveal nothing. Crucially they are NOT the
    // enumerable Spatie default `fd-1`, `fd-2`, `fd-3`.
    $collisions = array_slice($slugs, 1);
    foreach ($collisions as $s) {
        expect($s)->toMatch('/^fd-[0-9a-f]{4}$/');
    }
    expect($collisions)->not->toContain('fd-1', 'fd-2', 'fd-3');

    // Every slug is unique (the DB unique constraint + retry loop).
    expect(array_unique($slugs))->toHaveCount(4);
});

it('resolves a designer by designer-profile UUID when the slug misses', function () {
    $user = makeVisibilityDesigner(['display_name' => 'Studio JS']);
    $profileId = $user->designerProfile->id;

    $resolved = app(ProfileService::class)->getDesignerBySlug($profileId);

    expect($resolved?->id)->toBe($user->id);
});

it('returns null for an unknown slug that is not a UUID', function () {
    makeVisibilityDesigner(['display_name' => 'Studio JS']);

    expect(app(ProfileService::class)->getDesignerBySlug('does-not-exist'))->toBeNull();
});

it('returns null for a UUID that matches no designer profile', function () {
    expect(app(ProfileService::class)->getDesignerBySlug((string) Str::uuid()))->toBeNull();
});

// ── Backfill command ───────────────────────────────────────────────

it('backfills designer profiles with a NULL slug', function () {
    $user = makeVisibilityDesigner(['display_name' => 'Backfill Me']);
    DesignerProfile::where('id', $user->designerProfile->id)->update(['slug' => null]);

    $this->artisan('designers:backfill-slugs')
        ->expectsOutputToContain('Backfilled 1 designer profile slug')
        ->assertSuccessful();

    expect($user->designerProfile->refresh()->slug)->not->toBeNull();
});

it('backfill dry-run reports without writing', function () {
    $user = makeVisibilityDesigner(['display_name' => 'Dry Run']);
    DesignerProfile::where('id', $user->designerProfile->id)->update(['slug' => null]);

    $this->artisan('designers:backfill-slugs', ['--dry-run' => true])
        ->expectsOutputToContain('[dry-run] Would backfill 1')
        ->assertSuccessful();

    expect($user->designerProfile->refresh()->slug)->toBeNull();
});

it('backfill is a no-op when every profile already has a slug', function () {
    makeVisibilityDesigner(['display_name' => 'Already Slugged']);

    $this->artisan('designers:backfill-slugs')
        ->expectsOutputToContain('No designer profiles with a missing slug')
        ->assertSuccessful();
});

// ── Visibility model ───────────────────────────────────────────────

it('defaults workshop to private and everything else public', function () {
    $profile = makeVisibilityDesigner()->designerProfile;
    $vis = $profile->effectiveVisibility();

    expect($vis['workshop'])->toBeFalse();
    expect($vis['bio'])->toBeTrue();
    expect($vis['pricing'])->toBeTrue();
    expect($vis['stats'])->toBeTrue();
});

it('layers the stored map over the defaults', function () {
    $profile = makeVisibilityDesigner(['public_visibility' => ['bio' => false, 'workshop' => true]])
        ->designerProfile;
    $vis = $profile->effectiveVisibility();

    expect($vis['bio'])->toBeFalse();      // overridden
    expect($vis['workshop'])->toBeTrue();  // overridden
    expect($vis['pricing'])->toBeTrue();   // still default
});

it('scrubs hidden sections on the in-memory model', function () {
    $profile = makeVisibilityDesigner([
        'display_name' => 'Hidden Co',
        'bio' => 'my secret bio',
        'workshop_name' => 'Backroom Studio',
        'workshop_address' => '12 Quiet Lane',
        'public_visibility' => ['bio' => false],
    ])->designerProfile;

    $profile->applyPublicVisibility();

    expect($profile->bio)->toBeNull();                  // hidden
    expect($profile->workshop_name)->toBeNull();        // hidden by default
    expect($profile->workshop_address)->toBeNull();
    expect($profile->display_name)->toBe('Hidden Co');  // always public
});

// ── GraphQL resolver: owner vs public ──────────────────────────────

function queryDesigner(string $slug): \Illuminate\Testing\TestResponse
{
    return test()->postJson('/graphql', [
        'query' => 'query D($slug: String!) {
            designer(slug: $slug) {
                id
                phone
                email
                city
                designerProfile {
                    bio
                    workshopName
                    workshopAddress
                    publicVisibility
                }
            }
        }',
        'variables' => ['slug' => $slug],
    ]);
}

it('hides private sections from an unauthenticated visitor', function () {
    $user = makeVisibilityDesigner([
        'display_name' => 'Public Co',
        'bio' => 'visible bio',
        'workshop_name' => 'Secret Workshop',
        'workshop_address' => '99 Hidden St',
    ]);

    $res = queryDesigner('public-co');
    $res->assertSuccessful();

    $profile = $res->json('data.designer.designerProfile');
    expect($profile['bio'])->toBe('visible bio');         // default public
    expect($profile['workshopName'])->toBeNull();          // default private
    expect($profile['workshopAddress'])->toBeNull();
});

it('shows the owner their full profile including private sections', function () {
    $user = makeVisibilityDesigner([
        'display_name' => 'Owner Co',
        'workshop_name' => 'My Workshop',
        'workshop_address' => '1 Owner Rd',
    ]);

    $res = test()->actingAs($user, 'sanctum')->postJson('/graphql', [
        'query' => 'query D($slug: String!) {
            designer(slug: $slug) {
                designerProfile { workshopName workshopAddress }
            }
        }',
        'variables' => ['slug' => 'owner-co'],
    ]);
    $res->assertSuccessful();

    $profile = $res->json('data.designer.designerProfile');
    expect($profile['workshopName'])->toBe('My Workshop');
    expect($profile['workshopAddress'])->toBe('1 Owner Rd');
});

it('never exposes phone or email on the public designer query', function () {
    makeVisibilityDesigner(['display_name' => 'NoPii Co'], [
        'phone' => '+233241112223',
        'email' => 'designer@example.com',
    ]);

    $res = queryDesigner('nopii-co');
    $res->assertSuccessful();

    expect($res->json('data.designer.phone'))->toBeNull();
    expect($res->json('data.designer.email'))->toBeNull();
});

it('honours a designer opting their workshop into public view', function () {
    makeVisibilityDesigner([
        'display_name' => 'Open Co',
        'workshop_name' => 'Open Studio',
        'public_visibility' => ['workshop' => true],
    ]);

    $res = queryDesigner('open-co');
    $res->assertSuccessful();

    expect($res->json('data.designer.designerProfile.workshopName'))->toBe('Open Studio');
});

// ── updateProfile partial-merge ────────────────────────────────────

it('merges a visibility patch instead of replacing the whole map', function () {
    $user = makeVisibilityDesigner(['public_visibility' => ['bio' => false]]);

    app(ProfileService::class)->updateProfile($user, [
        'public_visibility' => ['workshop' => true],
    ]);

    $stored = $user->designerProfile->refresh()->public_visibility;
    expect($stored['bio'])->toBeFalse();      // preserved
    expect($stored['workshop'])->toBeTrue();  // newly set
});

// ── me { designerProfile } owner contract ──────────────────────────
// /profile/edit hydrates from MY_DESIGNER_PROFILE (the `me` query),
// NOT the slug-keyed designer(slug:) path. Lock the full editable set
// the frontend depends on so a future schema/resolver change can't
// silently blank the edit form again.

it('me { designerProfile } returns the full editable set for the owner', function () {
    $user = makeVisibilityDesigner([
        'display_name' => 'Owner Edit Co',
        'bio' => 'owner bio',
        'specializations' => ['kaba-and-slit', 'agbada'],
        'pricing_min' => 12000,
        'pricing_max' => 80000,
        'workshop_name' => 'Owner Workshop',
        'workshop_address' => '7 Owner Ave',
        'portfolio_images' => [
            ['url' => 'a.jpg', 'thumbnail_url' => 'a_t.jpg', 'caption' => 'one', 'order' => 0],
            ['url' => 'b.jpg', 'thumbnail_url' => 'b_t.jpg', 'caption' => 'two', 'order' => 1],
        ],
    ]);

    $res = test()->actingAs($user, 'sanctum')->postJson('/graphql', [
        'query' => 'query {
            me {
                id
                designerProfile {
                    slug
                    displayName
                    bio
                    specializations
                    pricingMin
                    pricingMax
                    portfolioImages
                    isAcceptingOrders
                    workshopName
                    workshopAddress
                    publicVisibility
                }
            }
        }',
    ]);
    $res->assertSuccessful();

    $p = $res->json('data.me.designerProfile');
    expect($p['slug'])->not->toBeNull();
    expect($p['displayName'])->toBe('Owner Edit Co');
    expect($p['bio'])->toBe('owner bio');
    expect($p['specializations'])->toBe(['kaba-and-slit', 'agbada']);
    expect($p['pricingMin'])->toBe(12000);
    // Workshop is private-by-default, but the OWNER must still see it
    // (they're editing it). Regression guard for the blank-form bug.
    expect($p['workshopName'])->toBe('Owner Workshop');
    expect($p['workshopAddress'])->toBe('7 Owner Ave');
    expect($p['portfolioImages'])->toHaveCount(2);
    expect($p['publicVisibility'])->toBeArray();
});

// ── Social links per-entry public flag ─────────────────────────────

it('only surfaces social_links entries with public=true to a non-owner', function () {
    $owner = makeVisibilityDesigner([
        'display_name' => 'Social Designer',
        'social_links' => [
            'instagram' => ['value' => 'adwoa', 'public' => true],
            'tiktok' => ['value' => 'adwoastudio', 'public' => false],
            'website' => ['value' => 'https://adwoastudio.com', 'public' => true],
        ],
    ]);
    $slug = $owner->designerProfile->slug;

    $visitor = User::factory()->client()->create();

    $res = $this->actingAs($visitor, 'sanctum')->postJson('/graphql', [
        'query' => 'query ($slug: String!) {
            designer(slug: $slug) {
                designerProfile { socialLinks }
            }
        }',
        'variables' => ['slug' => $slug],
    ]);
    $res->assertSuccessful();

    $links = $res->json('data.designer.designerProfile.socialLinks');
    expect($links)->toHaveKey('instagram')
        ->and($links)->toHaveKey('website')
        ->and($links)->not->toHaveKey('tiktok');
});

it('returns the full social_links map (including private entries) to the owner', function () {
    $owner = makeVisibilityDesigner([
        'social_links' => [
            'instagram' => ['value' => 'adwoa', 'public' => true],
            'tiktok' => ['value' => 'adwoastudio', 'public' => false],
        ],
    ]);

    $res = $this->actingAs($owner, 'sanctum')->postJson('/graphql', [
        'query' => 'query { me { designerProfile { socialLinks } } }',
    ]);
    $res->assertSuccessful();

    $links = $res->json('data.me.designerProfile.socialLinks');
    expect($links)->toHaveKey('instagram')
        ->and($links)->toHaveKey('tiktok')
        ->and($links['tiktok']['public'])->toBeFalse();
});
