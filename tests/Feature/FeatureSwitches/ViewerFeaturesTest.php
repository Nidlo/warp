<?php

declare(strict_types=1);

use App\Enums\FeatureKey;
use App\Models\DesignerProfile;
use App\Models\User;
use App\Services\FeatureSwitches;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->user = User::factory()->create();
    $this->switches = app(FeatureSwitches::class);
});

function viewerFeatures(): array
{
    return test()->postJson('/graphql', ['query' => '{ me { features } }'])
        ->assertJsonMissingPath('errors')
        ->json('data.me.features');
}

it('lists no features while every switch is off', function (): void {
    $this->actingAs($this->user, 'web');

    expect(viewerFeatures())->toBe([]);
});

it('lists a feature switched on for the viewer only', function (): void {
    $this->switches->update(FeatureKey::AccountSwitcher, false, [$this->user->id]);

    $this->actingAs($this->user, 'web');

    expect(viewerFeatures())->toBe(['account_switcher']);
});

it('leaves a feature switched on for someone else off for the viewer', function (): void {
    $this->switches->update(FeatureKey::AccountSwitcher, false, [User::factory()->create()->id]);

    $this->actingAs($this->user, 'web');

    expect(viewerFeatures())->toBe([]);
});

it('lists a feature switched on for everyone', function (): void {
    $this->switches->update(FeatureKey::Ateliers, true);
    $this->switches->update(FeatureKey::TeamThread, false, [$this->user->id]);

    $this->actingAs($this->user, 'web');

    expect(viewerFeatures())->toBe(['ateliers', 'team_thread']);
});

it('never shows another user\'s features', function (): void {
    $profile = DesignerProfile::factory()->create(['user_id' => $this->user->id]);
    $this->switches->update(FeatureKey::AccountSwitcher, false, [$this->user->id]);

    $this->postJson('/graphql', [
        'query' => 'query ($slug: String!) { designer(slug: $slug) { features } }',
        'variables' => ['slug' => $profile->slug],
    ])->assertJsonPath('data.designer.features', []);
});

it('tells the viewer whether they have a client profile', function (): void {
    $this->actingAs($this->user, 'web');
    $this->postJson('/graphql', ['query' => '{ me { isClient } }'])->assertJsonPath('data.me.isClient', false);

    $this->user->clientProfile()->create();
    $this->postJson('/graphql', ['query' => '{ me { isClient } }'])->assertJsonPath('data.me.isClient', true);
});
