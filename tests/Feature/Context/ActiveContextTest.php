<?php

declare(strict_types=1);

use App\Enums\FeatureKey;
use App\Http\Middleware\ResolveActiveContext;
use App\Models\DesignerProfile;
use App\Models\Organization;
use App\Models\OrganizationMember;
use App\Models\User;
use App\Services\Context\ActiveContext;
use App\Services\FeatureSwitches;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Nuwave\Lighthouse\Testing\MocksResolvers;
use Nuwave\Lighthouse\Testing\UsesTestSchema;

uses(RefreshDatabase::class, UsesTestSchema::class, MocksResolvers::class);

beforeEach(function (): void {
    config(['lighthouse.schema_cache.enable' => false]);
    $this->schema = /** @lang GraphQL */ 'type Query { context: String! @mock }';
    $this->setUpTestSchema();
    $this->mockResolverExpects($this->any())
        ->willReturnCallback(fn (): string => app(ActiveContext::class)->value());

    $this->owner = User::factory()->create();
    $this->atelier = Organization::create(['name' => 'Kente House', 'owner_id' => $this->owner->id]);
    $this->member = User::factory()->create();
    $this->member->clientProfile()->create();
    OrganizationMember::create(['organization_id' => $this->atelier->id, 'user_id' => $this->member->id, 'role' => 'member', 'joined_at' => now()]);
    app(FeatureSwitches::class)->update(FeatureKey::Ateliers, true);
});

function contextAs(User $user, ?string $header = null, array $session = []): \Illuminate\Testing\TestResponse
{
    $headers = ['Referer' => 'http://localhost:3000/', 'Origin' => 'http://localhost:3000'];
    if ($header !== null) {
        $headers[ResolveActiveContext::HEADER] = $header;
    }

    return test()->actingAs($user, 'web')
        ->withSession($session)
        ->withHeaders($headers)
        ->postJson('/graphql', ['query' => '{ context }']);
}

it('defaults a client to the client context', function (): void {
    contextAs($this->member)->assertJsonPath('data.context', 'client');
});

it('defaults a designer to the designer context', function (): void {
    DesignerProfile::factory()->create(['user_id' => $this->member->id]);

    contextAs($this->member)->assertJsonPath('data.context', 'designer');
});

it('falls back to the default when the user has no profile for the asked context', function (): void {
    contextAs($this->member, 'designer')->assertJsonPath('data.context', 'client');
});

it('acts inside an atelier the user is a member of', function (): void {
    contextAs($this->member, 'organization:'.$this->atelier->id)
        ->assertJsonPath('data.context', 'organization:'.$this->atelier->id)
        ->assertSessionHas(ResolveActiveContext::SESSION_KEY, 'organization:'.$this->atelier->id);
});

it('acts inside an atelier the user owns', function (): void {
    contextAs($this->owner, 'organization:'.$this->atelier->id)
        ->assertJsonPath('data.context', 'organization:'.$this->atelier->id);
});

it('refuses a forged atelier id with the safe message and no data', function (string $id): void {
    $stranger = Organization::create(['name' => 'Batik Lane', 'owner_id' => $this->owner->id]);
    $value = $id === 'stranger' ? $stranger->id : $id;

    contextAs($this->member, 'organization:'.$value)
        ->assertJsonPath('errors.0.message', ResolveActiveContext::NO_ACCESS)
        ->assertJsonMissingPath('data');
})->with(['stranger', 'not-a-uuid', '00000000-0000-4000-8000-000000000000']);

it('refuses a revoked membership stored in the session, then loads the personal context', function (): void {
    OrganizationMember::query()->where('user_id', $this->member->id)->delete();

    contextAs($this->member, session: [ResolveActiveContext::SESSION_KEY => 'organization:'.$this->atelier->id])
        ->assertJsonPath('errors.0.message', ResolveActiveContext::NO_ACCESS)
        ->assertSessionMissing(ResolveActiveContext::SESSION_KEY);

    contextAs($this->member)->assertJsonPath('data.context', 'client');
});

it('refuses an atelier context while ateliers are switched off', function (): void {
    app(FeatureSwitches::class)->update(FeatureKey::Ateliers, false);

    contextAs($this->member, 'organization:'.$this->atelier->id)
        ->assertJsonPath('errors.0.message', ResolveActiveContext::NO_ACCESS);
});
