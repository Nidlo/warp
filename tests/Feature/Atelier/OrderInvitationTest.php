<?php

declare(strict_types=1);

use App\Enums\DefaultAtelierRole;
use App\Enums\FeatureKey;
use App\Enums\NotificationType;
use App\Http\Middleware\ResolveActiveContext;
use App\Models\AuditLog;
use App\Models\DesignerProfile;
use App\Models\Order;
use App\Models\OrderAssignment;
use App\Models\OrderInvitation;
use App\Models\Organization;
use App\Models\OrganizationMember;
use App\Models\User;
use App\Services\Atelier\AtelierService;
use App\Services\Atelier\OrderAssignmentService;
use App\Services\Atelier\OrderInvitationService;
use App\Services\FeatureSwitches;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;

uses(RefreshDatabase::class);

const INVITE_COLLABORATOR = 'mutation ($orderId: ID!, $contact: String!, $instructions: String!) { inviteOrderCollaborator(orderId: $orderId, contact: $contact, instructions: $instructions) { id contact instructions link } }';
const ACCEPT_COLLABORATOR = 'mutation ($token: String!) { acceptOrderCollaboratorInvite(token: $token) { id assigneeName external order { id } } }';
const PREVIEW_COLLABORATOR = 'query ($token: String!) { orderCollaboratorInvite(token: $token) { inviterName garment instructions atelierName } }';
const COLLAB_ORDER = 'query ($id: ID!) { order(id: $id) { id viewerCan confirmedPrice viewerCanAssign assignments { assigneeName external } collaboratorInvites { contact } } }';
const COLLAB_RELEASE = 'mutation ($id: ID!) { releaseOrderAssignment(id: $id) }';

beforeEach(function (): void {
    app(FeatureSwitches::class)->update(FeatureKey::Ateliers, true);
    app(FeatureSwitches::class)->update(FeatureKey::TeamProduction, true);

    $this->owner = collabDesigner('Kente', 'kente@example.com');
    $this->atelier = app(AtelierService::class)->create($this->owner, ['name' => 'Kente House']);
    $this->esi = collabDesigner('Esi', 'esi@example.com');
    $this->client = User::factory()->client()->create();
    $this->order = Order::factory()->create([
        'client_id' => $this->client->id,
        'designer_id' => $this->owner->id,
        'organization_id' => $this->atelier->id,
        'status' => 'confirmed',
        'confirmed_price' => 120000,
    ]);
    $this->context = 'organization:'.$this->atelier->id;
});

it('lets an outside designer join one atelier order and see only what outsiders may', function (): void {
    $invite = collabInvite($this->owner, $this->order->id, 'Esi@Example.com', 'Beading', $this->context)
        ->assertJsonMissingPath('errors')
        ->json('data.inviteOrderCollaborator');
    expect($invite['contact'])->toBe('esi@example.com')
        ->and($invite['link'])->toStartWith('/work/');
    $token = substr($invite['link'], strlen('/work/'));

    expect(OrderInvitation::query()->sole()->token_hash)->toBe(OrderInvitation::hashToken($token))
        ->and($this->esi->notifications()->sole()->type)->toBe(NotificationType::OrderInvite)
        ->and(AuditLog::query()->where('action', 'atelier.collaborator_invited')->exists())->toBeTrue();

    expect(collabGql($this->esi, PREVIEW_COLLABORATOR, ['token' => $token], 'designer')->json('data.orderCollaboratorInvite'))
        ->toMatchArray(['inviterName' => 'Kente', 'instructions' => 'Beading', 'atelierName' => 'Kente House']);

    $assignment = collabGql($this->esi, ACCEPT_COLLABORATOR, ['token' => $token], 'designer')
        ->assertJsonMissingPath('errors')
        ->json('data.acceptOrderCollaboratorInvite');
    expect($assignment['external'])->toBeTrue()
        ->and($assignment['order']['id'])->toBe($this->order->id);

    $seen = collabGql($this->esi, COLLAB_ORDER, ['id' => $this->order->id], 'designer')
        ->assertJsonMissingPath('errors')
        ->json('data.order');
    expect($seen['viewerCan'])->toEqualCanonicalizing(['see_materials', 'see_comments'])
        ->and($seen['confirmedPrice'])->toBeNull()
        ->and($seen['viewerCanAssign'])->toBeFalse()
        ->and($seen['assignments'])->toBeNull()
        ->and($seen['collaboratorInvites'])->toBeNull();

    expect(collabGql($this->owner, COLLAB_ORDER, ['id' => $this->order->id], $this->context)->json('data.order.assignments'))
        ->toBe([['assigneeName' => 'Esi', 'external' => true]]);

    $work = collabGql($this->esi, '{ myWork { instructions order { id } } }', [], 'designer')->json('data.myWork');
    expect($work)->toHaveCount(1)
        ->and($work[0]['order']['id'])->toBe($this->order->id);

    expect(collabGql($this->esi, ACCEPT_COLLABORATOR, ['token' => $token], 'designer')->json('errors.0.message'))
        ->toBe(OrderInvitationService::INVALID);
});

it('lets a solo designer bring someone onto their own order', function (): void {
    $solo = collabDesigner('Adjoa', 'adjoa@example.com');
    $order = Order::factory()->create([
        'client_id' => $this->client->id,
        'designer_id' => $solo->id,
        'organization_id' => null,
        'status' => 'confirmed',
        'confirmed_price' => 90000,
    ]);

    $token = collabToken(collabInvite($solo, $order->id, 'esi@example.com', 'Embroidery', 'designer'));
    collabGql($this->esi, ACCEPT_COLLABORATOR, ['token' => $token], 'designer')->assertJsonMissingPath('errors');

    $seen = collabGql($this->esi, COLLAB_ORDER, ['id' => $order->id], 'designer')->json('data.order');
    expect($seen['viewerCan'])->toEqualCanonicalizing(['see_materials', 'see_comments'])
        ->and($seen['confirmedPrice'])->toBeNull();

    $mine = collabGql($solo, COLLAB_ORDER, ['id' => $order->id], 'designer')->json('data.order');
    expect($mine['confirmedPrice'])->toBe(90000)
        ->and($mine['viewerCanAssign'])->toBeTrue()
        ->and($mine['assignments'])->toBe([['assigneeName' => 'Esi', 'external' => true]]);

    $row = OrderAssignment::query()->sole();
    collabGql($solo, COLLAB_RELEASE, ['id' => $row->id], 'designer')->assertJsonPath('data.releaseOrderAssignment', true);
    expect(collabGql($this->esi, COLLAB_ORDER, ['id' => $order->id], 'designer')->json('errors.0.extensions.validation.authorization.0'))
        ->toBe('You do not have access to this order.');
});

it('keeps the collaborator out of the atelier\'s other orders', function (): void {
    $token = collabToken(collabInvite($this->owner, $this->order->id, 'esi@example.com', 'Beading', $this->context));
    collabGql($this->esi, ACCEPT_COLLABORATOR, ['token' => $token], 'designer');
    $other = Order::factory()->create([
        'client_id' => $this->client->id,
        'designer_id' => $this->owner->id,
        'organization_id' => $this->atelier->id,
        'status' => 'confirmed',
    ]);

    $response = collabGql($this->esi, COLLAB_ORDER, ['id' => $other->id], 'designer');
    expect($response->json('errors.0.extensions.validation.authorization.0'))->toBe('You do not have access to this order.')
        ->and($response->json('data.order'))->toBeNull();
});

it('ends access when the collaborator is released', function (): void {
    $token = collabToken(collabInvite($this->owner, $this->order->id, 'esi@example.com', 'Beading', $this->context));
    $row = collabGql($this->esi, ACCEPT_COLLABORATOR, ['token' => $token], 'designer')->json('data.acceptOrderCollaboratorInvite.id');

    collabGql($this->owner, COLLAB_RELEASE, ['id' => $row], $this->context)->assertJsonPath('data.releaseOrderAssignment', true);

    expect(collabGql($this->esi, COLLAB_ORDER, ['id' => $this->order->id], 'designer')->json('errors.0.extensions.validation.authorization.0'))
        ->toBe('You do not have access to this order.')
        ->and(collabGql($this->esi, '{ myWork { id } }', [], 'designer')->json('data.myWork'))->toBe([]);
});

it('refuses a collaborator without a designer profile', function (): void {
    $token = collabToken(collabInvite($this->owner, $this->order->id, 'yaw@example.com', 'Beading', $this->context));
    $yaw = User::factory()->client()->create(['first_name' => 'Yaw', 'email' => 'yaw@example.com']);

    $error = collabGql($yaw, ACCEPT_COLLABORATOR, ['token' => $token], 'client')->json('errors.0');
    expect($error['message'])->toBe('Yaw needs a designer profile to take production work')
        ->and($error['extensions']['code'])->toBe(OrderAssignmentService::NEEDS_DESIGNER_PROFILE);
    expect(OrderAssignment::query()->exists())->toBeFalse();
});

it('refuses an invite opened by another account', function (): void {
    $token = collabToken(collabInvite($this->owner, $this->order->id, 'esi@example.com', 'Beading', $this->context));
    $kwame = collabDesigner('Kwame', 'kwame@example.com');

    expect(collabGql($kwame, ACCEPT_COLLABORATOR, ['token' => $token], 'designer')->json('errors.0.message'))
        ->toBe(OrderInvitationService::NOT_FOR_YOU);
});

it('refuses an expired or revoked invite', function (): void {
    $expired = collabToken(collabInvite($this->owner, $this->order->id, 'esi@example.com', 'Beading', $this->context));
    OrderInvitation::query()->sole()->update(['expires_at' => now()->subMinute()]);
    expect(collabGql($this->esi, ACCEPT_COLLABORATOR, ['token' => $expired], 'designer')->json('errors.0.message'))
        ->toBe(OrderInvitationService::INVALID)
        ->and(collabGql($this->esi, PREVIEW_COLLABORATOR, ['token' => $expired], 'designer')->json('data.orderCollaboratorInvite'))->toBeNull();

    $invite = collabInvite($this->owner, $this->order->id, 'esi@example.com', 'Beading', $this->context)->json('data.inviteOrderCollaborator');
    expect(collabGql($this->owner, COLLAB_ORDER, ['id' => $this->order->id], $this->context)->json('data.order.collaboratorInvites'))
        ->toBe([['contact' => 'esi@example.com']]);
    collabGql($this->owner, 'mutation ($id: ID!) { revokeOrderCollaboratorInvite(id: $id) }', ['id' => $invite['id']], $this->context)
        ->assertJsonPath('data.revokeOrderCollaboratorInvite', true);

    expect(collabGql($this->esi, ACCEPT_COLLABORATOR, ['token' => collabToken($invite)], 'designer')->json('errors.0.message'))
        ->toBe(OrderInvitationService::INVALID);
});

it('sends an atelier member to assignment instead', function (): void {
    collabJoin($this->atelier, $this->esi, DefaultAtelierRole::Designer);

    expect(collabInvite($this->owner, $this->order->id, 'esi@example.com', 'Beading', $this->context)->json('errors.0.message'))
        ->toBe(OrderInvitationService::ALREADY_MEMBER);
});

it('refuses an invite from someone who cannot assign work', function (): void {
    $ama = collabDesigner('Ama', 'ama@example.com');
    collabJoin($this->atelier, $ama, DefaultAtelierRole::Designer);

    expect(collabInvite($ama, $this->order->id, 'esi@example.com', 'Beading', $this->context)->json('errors.0.message'))
        ->toBe(OrderAssignmentService::NO_PERMISSION);
    expect(collabInvite($this->esi, $this->order->id, 'esi@example.com', 'Beading', 'designer')->json('errors.0.message'))
        ->toBe(ResolveActiveContext::NO_ACCESS);
    expect(OrderInvitation::query()->exists())->toBeFalse();
});

it('lets the owner widen what the collaborator sees on the order', function (): void {
    app(FeatureSwitches::class)->update(FeatureKey::AtelierRoles, true);
    $token = collabToken(collabInvite($this->owner, $this->order->id, 'esi@example.com', 'Beading', $this->context));
    collabGql($this->esi, ACCEPT_COLLABORATOR, ['token' => $token], 'designer');

    $access = collabGql($this->owner, 'query ($id: ID!) { order(id: $id) { memberAccess { name roleName } } }', ['id' => $this->order->id], $this->context)
        ->json('data.order.memberAccess');
    expect($access)->toContain(['name' => 'Esi', 'roleName' => 'Outside']);

    collabGql(
        $this->owner,
        'mutation ($orderId: ID!, $userId: ID!) { setOrderMemberPermission(orderId: $orderId, userId: $userId, permission: "see_price", allowed: true) }',
        ['orderId' => $this->order->id, 'userId' => $this->esi->id],
        $this->context,
    )->assertJsonMissingPath('errors');

    expect(collabGql($this->esi, COLLAB_ORDER, ['id' => $this->order->id], 'designer')->json('data.order.confirmedPrice'))->toBe(120000);
});

function collabDesigner(string $name, string $email): User
{
    $user = User::factory()->designer()->create(['first_name' => $name, 'email' => $email]);
    DesignerProfile::factory()->create(['user_id' => $user->id, 'display_name' => $name]);

    return $user->refresh();
}

function collabJoin(Organization $atelier, User $user, DefaultAtelierRole $role): void
{
    OrganizationMember::create([
        'organization_id' => $atelier->id,
        'user_id' => $user->id,
        'atelier_role_id' => $atelier->defaultRole($role)->id,
        'joined_at' => now(),
    ]);
}

function collabInvite(User $user, string $orderId, string $contact, string $instructions, string $context): TestResponse
{
    return collabGql($user, INVITE_COLLABORATOR, ['orderId' => $orderId, 'contact' => $contact, 'instructions' => $instructions], $context);
}

/**
 * @param  TestResponse|array<string, mixed>  $invite
 */
function collabToken(TestResponse|array $invite): string
{
    $data = $invite instanceof TestResponse ? $invite->json('data.inviteOrderCollaborator') : $invite;

    return substr((string) $data['link'], strlen('/work/'));
}

/**
 * @param  array<string, mixed>  $variables
 */
function collabGql(User $user, string $query, array $variables, string $context): TestResponse
{
    app('auth')->forgetGuards();

    return test()->actingAs($user, 'web')
        ->withHeaders([
            'Referer' => 'http://localhost:3000/',
            'Origin' => 'http://localhost:3000',
            ResolveActiveContext::HEADER => $context,
        ])
        ->postJson('/graphql', ['query' => $query, 'variables' => $variables]);
}
