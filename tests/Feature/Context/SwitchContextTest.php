<?php

declare(strict_types=1);

use App\Enums\FeatureKey;
use App\GraphQL\Mutations\SwitchContext;
use App\Http\Middleware\ResolveActiveContext;
use App\Models\DesignerProfile;
use App\Models\Organization;
use App\Models\OrganizationMember;
use App\Models\User;
use App\Services\FeatureSwitches;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->user = User::factory()->create();
    $this->user->clientProfile()->create();
    DesignerProfile::factory()->create(['user_id' => $this->user->id]);
    $this->owned = Organization::create(['name' => 'Kente House', 'owner_id' => $this->user->id]);
    $other = User::factory()->create();
    $this->joined = Organization::create(['name' => 'Batik Lane', 'owner_id' => $other->id]);
    OrganizationMember::create(['organization_id' => $this->joined->id, 'user_id' => $this->user->id, 'role' => 'member', 'joined_at' => now()]);
    $this->stranger = Organization::create(['name' => 'Adinkra Co', 'owner_id' => $other->id]);
    app(FeatureSwitches::class)->update(FeatureKey::Ateliers, true);
    app(FeatureSwitches::class)->update(FeatureKey::AccountSwitcher, true);
});

function fromBrowser(User $user, string $query, array $variables = [], array $session = []): \Illuminate\Testing\TestResponse
{
    return test()->actingAs($user, 'web')
        ->withSession($session)
        ->withHeaders(['Referer' => 'http://localhost:3000/', 'Origin' => 'http://localhost:3000'])
        ->postJson('/graphql', ['query' => $query, 'variables' => $variables]);
}

it('lists the personal contexts, then every atelier the user owns or joined', function (): void {
    $contexts = fromBrowser($this->user, '{ myContexts { kind id name logoUrl } }')
        ->assertJsonMissingPath('errors')
        ->json('data.myContexts');

    expect(array_column($contexts, 'name'))->toBe(['Client', 'Designer', 'Batik Lane', 'Kente House'])
        ->and($contexts[0]['id'])->toBeNull()
        ->and($contexts[2])->toMatchArray(['kind' => 'organization', 'id' => $this->joined->id]);
});

it('hides ateliers while they are switched off', function (): void {
    app(FeatureSwitches::class)->update(FeatureKey::Ateliers, false);

    $contexts = fromBrowser($this->user, '{ myContexts { name } }')->json('data.myContexts');

    expect(array_column($contexts, 'name'))->toBe(['Client', 'Designer']);
});

it('switches to an atelier and keeps it for the session', function (): void {
    fromBrowser($this->user, 'mutation ($id: ID) { switchContext(kind: "organization", id: $id) }', ['id' => $this->owned->id])
        ->assertJsonPath('data.switchContext', 'organization:'.$this->owned->id)
        ->assertSessionHas(ResolveActiveContext::SESSION_KEY, 'organization:'.$this->owned->id);

    fromBrowser($this->user, '{ me { activeContext } }', session: [ResolveActiveContext::SESSION_KEY => 'organization:'.$this->owned->id])
        ->assertJsonPath('data.me.activeContext', 'organization:'.$this->owned->id);
});

it('switches between client and designer', function (): void {
    fromBrowser($this->user, 'mutation { switchContext(kind: "client") }')
        ->assertJsonPath('data.switchContext', 'client')
        ->assertSessionHas(ResolveActiveContext::SESSION_KEY, 'client');
});

it('refuses an atelier the user does not belong to', function (): void {
    fromBrowser($this->user, 'mutation ($id: ID) { switchContext(kind: "organization", id: $id) }', ['id' => $this->stranger->id])
        ->assertJsonPath('errors.0.message', ResolveActiveContext::NO_ACCESS)
        ->assertJsonPath('data', null);
});

it('refuses a profile the user does not hold', function (): void {
    $client = User::factory()->create();
    $client->clientProfile()->create();

    fromBrowser($client, 'mutation { switchContext(kind: "designer") }')
        ->assertJsonPath('errors.0.message', SwitchContext::NOT_AVAILABLE);
});

it('never shows another user their active context', function (): void {
    $profile = DesignerProfile::query()->where('user_id', $this->user->id)->sole();

    $this->postJson('/graphql', [
        'query' => 'query ($slug: String!) { designer(slug: $slug) { activeContext } }',
        'variables' => ['slug' => $profile->slug],
    ])->assertJsonPath('data.designer.activeContext', null);
});

it('refuses to switch while the account switcher is off', function (): void {
    app(FeatureSwitches::class)->update(FeatureKey::AccountSwitcher, false);

    fromBrowser($this->user, 'mutation { switchContext(kind: "client") }')
        ->assertJsonPath('errors.0.message', \App\GraphQL\Directives\FeatureDirective::UNAVAILABLE);
});
