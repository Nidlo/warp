<?php

declare(strict_types=1);

use App\Enums\DefaultAtelierRole;
use App\Enums\FeatureKey;
use App\Enums\NotificationType;
use App\Http\Middleware\ResolveActiveContext;
use App\Models\DesignerProfile;
use App\Models\Notification;
use App\Models\Organization;
use App\Models\OrganizationInvitation;
use App\Models\OrganizationMember;
use App\Models\User;
use App\Services\Atelier\AtelierInvitationService;
use App\Services\Atelier\AtelierService;
use App\Services\FeatureSwitches;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Queue::fake();
    app(FeatureSwitches::class)->update(FeatureKey::Ateliers, true);
    $this->owner = User::factory()->designer()->create(['first_name' => 'Ama']);
    DesignerProfile::factory()->create(['user_id' => $this->owner->id]);
    $this->atelier = app(AtelierService::class)->create($this->owner, ['name' => 'Kente House']);
    $this->designerRole = $this->atelier->defaultRole(DefaultAtelierRole::Designer);
});

function inviteGql(User $user, string $query, array $variables = []): TestResponse
{
    return test()->actingAs($user, 'sanctum')->postJson('/graphql', ['query' => $query, 'variables' => $variables]);
}

function issueInvite(Organization $atelier, User $actor, string $roleId, ?string $contact = null): string
{
    return app(AtelierInvitationService::class)->invite($atelier, $actor, $roleId, $contact)['token'];
}

const INVITE = 'mutation ($atelierId: ID!, $roleId: ID!, $contact: String) { inviteToAtelier(atelierId: $atelierId, roleId: $roleId, contact: $contact) { link invitation { contact roleName status } } }';
const ACCEPT = 'mutation ($token: String!) { acceptAtelierInvite(token: $token) { id name } }';

it('creates an open invite link and stores only the token hash', function (): void {
    $response = inviteGql($this->owner, INVITE, ['atelierId' => $this->atelier->id, 'roleId' => $this->designerRole->id])
        ->assertJsonMissingPath('errors')
        ->assertJsonPath('data.inviteToAtelier.invitation.roleName', 'Designer')
        ->assertJsonPath('data.inviteToAtelier.invitation.status', 'pending');

    $token = str_replace('/join/', '', $response->json('data.inviteToAtelier.link'));
    $invitation = OrganizationInvitation::query()->sole();

    expect(strlen($token))->toBe(64)
        ->and($invitation->token_hash)->toBe(hash('sha256', $token))
        ->and(json_encode($invitation->toArray()))->not->toContain($token);
});

it('notifies an existing user invited by email, with the link', function (): void {
    $kojo = User::factory()->create(['email' => 'kojo@example.com']);

    inviteGql($this->owner, INVITE, ['atelierId' => $this->atelier->id, 'roleId' => $this->designerRole->id, 'contact' => ' Kojo@Example.com '])
        ->assertJsonPath('data.inviteToAtelier.invitation.contact', 'kojo@example.com');

    $notification = Notification::query()->where('user_id', $kojo->id)->sole();
    expect($notification->type)->toBe(NotificationType::AtelierInvite)
        ->and($notification->action_url)->toStartWith('/join/');
});

it('joins with the invited role', function (): void {
    $token = issueInvite($this->atelier, $this->owner, $this->designerRole->id);
    $joiner = User::factory()->create();

    inviteGql($joiner, ACCEPT, ['token' => $token])
        ->assertJsonMissingPath('errors')
        ->assertJsonPath('data.acceptAtelierInvite.name', 'Kente House');

    $member = OrganizationMember::query()->where('user_id', $joiner->id)->sole();
    expect($member->atelier_role_id)->toBe($this->designerRole->id)
        ->and(OrganizationInvitation::query()->sole()->status())->toBe('used');
});

it('refuses a used, expired, revoked or unknown invite with one message', function (string $case): void {
    $token = issueInvite($this->atelier, $this->owner, $this->designerRole->id);
    $invitation = OrganizationInvitation::query()->sole();
    match ($case) {
        'used' => $invitation->update(['used_at' => now()]),
        'expired' => $invitation->update(['expires_at' => now()->subMinute()]),
        'revoked' => app(AtelierInvitationService::class)->revoke($invitation, $this->owner),
        'unknown' => $token = str_repeat('a', 64),
    };

    $joiner = User::factory()->create();
    inviteGql($joiner, ACCEPT, ['token' => $token])
        ->assertJsonPath('errors.0.message', AtelierInvitationService::INVALID);
    expect($this->atelier->hasMember($joiner))->toBeFalse();
})->with(['used', 'expired', 'revoked', 'unknown']);

it('refuses an invite sent to someone else', function (): void {
    $kojo = User::factory()->create(['email' => 'kojo@example.com']);
    $token = issueInvite($this->atelier, $this->owner, $this->designerRole->id, 'kojo@example.com');

    inviteGql(User::factory()->create(), ACCEPT, ['token' => $token])
        ->assertJsonPath('errors.0.message', AtelierInvitationService::NOT_FOR_YOU);
    expect($this->atelier->hasMember($kojo))->toBeFalse();
});

it('lets the matching account join an invite sent before it signed up', function (): void {
    $token = issueInvite($this->atelier, $this->owner, $this->designerRole->id, '024 123 4567');
    $esi = User::factory()->create(['phone' => '+233241234567']);

    inviteGql($esi, ACCEPT, ['token' => $token])->assertJsonMissingPath('errors');
    expect($this->atelier->hasMember($esi))->toBeTrue();
});

it('lets an admin invite but not a designer member', function (string $role, bool $allowed): void {
    $member = User::factory()->create();
    OrganizationMember::create([
        'organization_id' => $this->atelier->id,
        'user_id' => $member->id,
        'atelier_role_id' => $this->atelier->defaultRole(DefaultAtelierRole::from($role))->id,
        'joined_at' => now(),
    ]);

    $response = inviteGql($member, INVITE, ['atelierId' => $this->atelier->id, 'roleId' => $this->designerRole->id]);

    $allowed
        ? $response->assertJsonMissingPath('errors')
        : $response->assertJsonPath('errors.0.message', AtelierInvitationService::NO_PERMISSION);
})->with([
    'admin' => ['admin', true],
    'designer' => ['designer', false],
]);

it('refuses to invite with the owner role or a role of another atelier', function (): void {
    $other = app(AtelierService::class)->create($this->owner, ['name' => 'Batik Lane']);

    foreach ([$this->atelier->defaultRole(DefaultAtelierRole::Owner)->id, $other->defaultRole(DefaultAtelierRole::Designer)->id] as $roleId) {
        inviteGql($this->owner, INVITE, ['atelierId' => $this->atelier->id, 'roleId' => $roleId])
            ->assertJsonPath('errors.0.extensions.validation.roleId.0', 'Choose a role for this person.');
    }
});

it('hides an atelier from someone outside it', function (): void {
    inviteGql(User::factory()->create(), INVITE, ['atelierId' => $this->atelier->id, 'roleId' => $this->designerRole->id])
        ->assertJsonPath('errors.0.message', ResolveActiveContext::NO_ACCESS);
});

it('previews a usable invite to anyone and nothing for an unusable one', function (): void {
    $token = issueInvite($this->atelier, $this->owner, $this->designerRole->id);
    $query = 'query ($token: String!) { atelierInvite(token: $token) { atelierName roleName } }';

    test()->postJson('/graphql', ['query' => $query, 'variables' => ['token' => $token]])
        ->assertJsonPath('data.atelierInvite', ['atelierName' => 'Kente House', 'roleName' => 'Designer']);

    OrganizationInvitation::query()->update(['revoked_at' => now()]);
    test()->postJson('/graphql', ['query' => $query, 'variables' => ['token' => $token]])
        ->assertJsonPath('data.atelierInvite', null);
});

it('lists the invites with their status for the owner', function (): void {
    issueInvite($this->atelier, $this->owner, $this->designerRole->id, 'kojo@example.com');
    $revoked = issueInvite($this->atelier, $this->owner, $this->designerRole->id);
    app(AtelierInvitationService::class)->revoke(
        OrganizationInvitation::query()->where('token_hash', hash('sha256', $revoked))->sole(),
        $this->owner,
    );

    inviteGql($this->owner, 'query ($id: ID!) { atelierInvitations(atelierId: $id) { status } }', ['id' => $this->atelier->id])
        ->assertJsonMissingPath('errors')
        ->assertJsonCount(2, 'data.atelierInvitations');
});
