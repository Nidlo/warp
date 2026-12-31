<?php

declare(strict_types=1);

use App\Enums\DefaultAtelierRole;
use App\Enums\FeatureKey;
use App\Http\Middleware\ResolveActiveContext;
use App\Models\AuditLog;
use App\Models\DesignerProfile;
use App\Models\Organization;
use App\Models\OrganizationMember;
use App\Models\User;
use App\Services\Atelier\AtelierInvitationService;
use App\Services\Atelier\AtelierService;
use App\Services\FeatureSwitches;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    app(FeatureSwitches::class)->update(FeatureKey::Ateliers, true);
    app(FeatureSwitches::class)->update(FeatureKey::AccountSwitcher, true);
    $this->owner = User::factory()->designer()->create(['first_name' => 'Ama']);
    DesignerProfile::factory()->create(['user_id' => $this->owner->id, 'display_name' => 'Ama Owusu']);
    $this->atelier = app(AtelierService::class)->create($this->owner, ['name' => 'Kente House']);
    $this->member = User::factory()->create(['first_name' => 'Kojo', 'phone' => '+233241000009']);
    $this->member->clientProfile()->create();
    joinAs($this->atelier, $this->member, DefaultAtelierRole::Designer);
});

function joinAs(Organization $atelier, User $user, DefaultAtelierRole $role): void
{
    OrganizationMember::create([
        'organization_id' => $atelier->id,
        'user_id' => $user->id,
        'atelier_role_id' => $atelier->defaultRole($role)->id,
        'joined_at' => now(),
    ]);
}

function memberGql(User $user, string $query, array $variables = [], array $session = []): TestResponse
{
    return test()->actingAs($user, 'web')
        ->withSession($session)
        ->withHeaders(['Referer' => 'http://localhost:3000/', 'Origin' => 'http://localhost:3000'])
        ->postJson('/graphql', ['query' => $query, 'variables' => $variables]);
}

const LEAVE = 'mutation ($id: ID!) { leaveAtelier(atelierId: $id) }';
const REMOVE = 'mutation ($id: ID!, $userId: ID!) { removeAtelierMember(atelierId: $id, userId: $userId) }';

it('lists the members, owner first, with no contact details', function (): void {
    $response = memberGql($this->member, 'query ($id: ID!) { atelierMembers(atelierId: $id) { name roleName isOwner isYou } }', ['id' => $this->atelier->id])
        ->assertJsonMissingPath('errors')
        ->assertJsonPath('data.atelierMembers', [
            ['name' => 'Ama Owusu', 'roleName' => 'Owner', 'isOwner' => true, 'isYou' => false],
            ['name' => 'Kojo', 'roleName' => 'Designer', 'isOwner' => false, 'isYou' => true],
        ]);

    expect($response->getContent())->not->toContain('+233241000009');
});

it('lists every atelier a member belongs to in the switcher', function (): void {
    $second = app(AtelierService::class)->create($this->owner, ['name' => 'Batik Lane']);
    joinAs($second, $this->member, DefaultAtelierRole::Finance);

    $names = memberGql($this->member, '{ myContexts { name } }')->json('data.myContexts.*.name');

    expect($names)->toContain('Kente House')->toContain('Batik Lane');
});

it('lets a member leave and drops the atelier from their session', function (): void {
    $context = 'organization:'.$this->atelier->id;

    memberGql($this->member, LEAVE, ['id' => $this->atelier->id], [ResolveActiveContext::SESSION_KEY => $context])
        ->assertJsonPath('data.leaveAtelier', true)
        ->assertSessionMissing(ResolveActiveContext::SESSION_KEY);

    expect($this->atelier->hasMember($this->member))->toBeFalse()
        ->and(AuditLog::query()->where('action', 'atelier.member_left')->exists())->toBeTrue();
});

it('refuses to let the owner leave', function (): void {
    memberGql($this->owner, LEAVE, ['id' => $this->atelier->id])
        ->assertJsonPath('errors.0.message', AtelierService::OWNER_CANNOT_LEAVE);

    expect($this->atelier->hasMember($this->owner))->toBeTrue();
});

it('lets the owner remove a member, who loses access at once', function (): void {
    memberGql($this->owner, REMOVE, ['id' => $this->atelier->id, 'userId' => $this->member->id])
        ->assertJsonPath('data.removeAtelierMember', true);

    expect(AuditLog::query()->where('action', 'atelier.member_removed')->exists())->toBeTrue();
});

it('refuses access to a removed member still acting inside the atelier', function (): void {
    $this->atelier->members()->where('user_id', $this->member->id)->delete();

    memberGql($this->member, '{ me { id } }', [], [ResolveActiveContext::SESSION_KEY => 'organization:'.$this->atelier->id])
        ->assertJsonPath('errors.0.message', ResolveActiveContext::NO_ACCESS);
});

it('refuses removal by a member without the manage-members permission', function (): void {
    $other = User::factory()->create();
    joinAs($this->atelier, $other, DefaultAtelierRole::Finance);

    memberGql($this->member, REMOVE, ['id' => $this->atelier->id, 'userId' => $other->id])
        ->assertJsonPath('errors.0.message', AtelierInvitationService::NO_PERMISSION);
    expect($this->atelier->hasMember($other))->toBeTrue();
});

it('never removes the owner', function (): void {
    $admin = User::factory()->create();
    joinAs($this->atelier, $admin, DefaultAtelierRole::Admin);

    memberGql($admin, REMOVE, ['id' => $this->atelier->id, 'userId' => $this->owner->id])
        ->assertJsonPath('errors.0.message', "The owner can't be removed");
});
