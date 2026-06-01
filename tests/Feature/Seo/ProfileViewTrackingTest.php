<?php

declare(strict_types=1);

use App\GraphQL\Mutations\TrackProfileView;
use App\Models\DesignerProfile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Redis;

uses(RefreshDatabase::class);

function graphQL(string $query, array $variables = []): \Illuminate\Testing\TestResponse
{
    return test()->postJson('/graphql', [
        'query' => $query,
        'variables' => $variables,
    ]);
}

it('increments profile view count with an end-of-week TTL (not 1 hour)', function () {
    $user = User::factory()->designer()->create();
    $profile = DesignerProfile::factory()->searchable()->create([
        'user_id' => $user->id,
        'display_name' => 'Test Designer',
    ]);

    Redis::shouldReceive('get')
        ->once()
        ->andReturn(null);

    $capturedTtl = null;
    Redis::shouldReceive('setex')
        ->once()
        ->withArgs(function (string $key, int $ttl, string $value) use (&$capturedTtl): bool {
            $capturedTtl = $ttl;

            return $value === '1';
        })
        ->andReturn(true);

    $response = graphQL('
        mutation TrackProfileView($slug: String!) {
            trackProfileView(slug: $slug)
        }
    ', ['slug' => $profile->slug]);

    $response->assertOk()
        ->assertJsonPath('data.trackProfileView', true);

    $profile->refresh();
    expect($profile->profile_views_count)->toBe(1)
        ->and($profile->profile_views_this_week)->toBe(1)
        // TTL must be > 1h (old buggy value) and <= 1 week.
        ->and($capturedTtl)->toBeGreaterThan(3600)
        ->and($capturedTtl)->toBeLessThanOrEqual(7 * 24 * 3600);
});

it('rate limits profile views from same IP', function () {
    $user = User::factory()->designer()->create();
    $profile = DesignerProfile::factory()->searchable()->create([
        'user_id' => $user->id,
        'display_name' => 'Rate Limited Designer',
    ]);

    Redis::shouldReceive('get')
        ->once()
        ->andReturn('1'); // Already viewed

    $response = graphQL('
        mutation TrackProfileView($slug: String!) {
            trackProfileView(slug: $slug)
        }
    ', ['slug' => $profile->slug]);

    $response->assertOk()
        ->assertJsonPath('data.trackProfileView', true);

    $profile->refresh();
    // Should NOT have incremented
    expect($profile->profile_views_count)->toBe(0);
});

it('returns false for non-existent slug', function () {
    Redis::shouldReceive('get')->never();

    $response = graphQL('
        mutation TrackProfileView($slug: String!) {
            trackProfileView(slug: $slug)
        }
    ', ['slug' => 'non-existent-slug']);

    $response->assertOk()
        ->assertJsonPath('data.trackProfileView', false);
});

it('returns designer slugs for sitemap', function () {
    $user1 = User::factory()->designer()->create();
    DesignerProfile::factory()->searchable()->create([
        'user_id' => $user1->id,
        'display_name' => 'Visible Designer',
    ]);

    $user2 = User::factory()->designer()->create();
    DesignerProfile::factory()->notSearchable()->create([
        'user_id' => $user2->id,
        'display_name' => 'Hidden Designer',
    ]);

    $response = graphQL('
        query {
            designerSlugs {
                slug
                updatedAt
            }
        }
    ');

    $response->assertOk();
    $slugs = $response->json('data.designerSlugs');

    expect($slugs)->toBeArray()
        ->toHaveCount(1)
        ->and($slugs[0]['slug'])->toBe('visible-designer');
});

it('excludes low-completeness profiles from sitemap slugs', function () {
    $user = User::factory()->designer()->create();
    DesignerProfile::factory()->create([
        'user_id' => $user->id,
        'display_name' => 'Incomplete Profile',
        'profile_completeness' => 50,
    ]);

    $response = graphQL('
        query {
            designerSlugs {
                slug
            }
        }
    ');

    $response->assertOk();
    expect($response->json('data.designerSlugs'))->toBeEmpty();
});

it('exposes profile view counts on designer profile', function () {
    $user = User::factory()->designer()->create();
    DesignerProfile::factory()->searchable()->create([
        'user_id' => $user->id,
        'display_name' => 'View Count Designer',
        'profile_views_count' => 42,
        'profile_views_this_week' => 7,
    ]);

    $response = test()->actingAs($user)->postJson('/graphql', [
        'query' => '
            query {
                me {
                    designerProfile {
                        profileViewsCount
                        profileViewsThisWeek
                    }
                }
            }
        ',
    ]);

    $response->assertOk()
        ->assertJsonPath('data.me.designerProfile.profileViewsCount', 42)
        ->assertJsonPath('data.me.designerProfile.profileViewsThisWeek', 7);
});

it('dedups by authenticated user id instead of IP when the viewer is logged in', function () {
    $viewer = User::factory()->client()->create();
    $owner = User::factory()->designer()->create();
    $profile = DesignerProfile::factory()->searchable()->create([
        'user_id' => $owner->id,
        'display_name' => 'Dedup Target',
    ]);

    Redis::shouldReceive('get')
        ->once()
        ->with("profile_view:{$profile->slug}:u:{$viewer->id}")
        ->andReturn(null);
    Redis::shouldReceive('setex')
        ->once()
        ->withArgs(fn (string $key): bool => $key === "profile_view:{$profile->slug}:u:{$viewer->id}")
        ->andReturn(true);

    test()->actingAs($viewer)->postJson('/graphql', [
        'query' => 'mutation ($slug: String!) { trackProfileView(slug: $slug) }',
        'variables' => ['slug' => $profile->slug],
    ])->assertOk();
});

it('computes secondsUntilEndOfWeek as a positive value inside one week', function () {
    // Mid-week probe: Wednesday noon should be roughly 4.5 days away from
    // the next Monday 00:00. The exact value isn't the point - the bounds
    // are: positive, under one full week, and shrinks as time advances.
    Carbon::setTestNow('2026-06-03 12:00:00'); // Wednesday
    $wednesdayTtl = TrackProfileView::secondsUntilEndOfWeek();

    Carbon::setTestNow('2026-06-07 23:59:59'); // Sunday just before reset
    $sundayTtl = TrackProfileView::secondsUntilEndOfWeek();

    Carbon::setTestNow(null);

    expect($wednesdayTtl)->toBeGreaterThan(0)
        ->and($wednesdayTtl)->toBeLessThanOrEqual(7 * 24 * 3600)
        ->and($sundayTtl)->toBeGreaterThan(0)
        ->and($sundayTtl)->toBeLessThan($wednesdayTtl);
});

it('reset-weekly command zeros the weekly counter but leaves the all-time count alone', function () {
    $owner = User::factory()->designer()->create();
    $profile = DesignerProfile::factory()->searchable()->create([
        'user_id' => $owner->id,
        'display_name' => 'Reset Target',
        'profile_views_count' => 240,
        'profile_views_this_week' => 12,
    ]);

    test()->artisan('profile-views:reset-weekly')
        ->expectsOutputToContain('Reset profile_views_this_week on 1 profile(s).')
        ->assertExitCode(0);

    $profile->refresh();
    expect($profile->profile_views_this_week)->toBe(0)
        ->and($profile->profile_views_count)->toBe(240); // all-time untouched
});
