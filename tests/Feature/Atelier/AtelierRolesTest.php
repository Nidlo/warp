<?php

declare(strict_types=1);

use App\Enums\AtelierPermission;
use App\Enums\DefaultAtelierRole;
use App\Enums\FeatureKey;
use App\Models\AtelierRole;
use App\Models\AuditLog;
use App\Models\DesignerProfile;
use App\Models\Organization;
use App\Models\OrganizationInvitation;
use App\Models\OrganizationMember;
use App\Models\User;
use App\Services\Atelier\AtelierService;
use App\Services\FeatureSwitches;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    app(FeatureSwitches::class)->update(FeatureKey::Ateliers, true);
    $this->owner = User::factory()->designer()->create();
    DesignerProfile::factory()->create(['user_id' => $this->owner->id]);
    $this->atelier = app(AtelierService::class)->create($this->owner, ['name' => 'Kente House']);
});

it('gives every new atelier the five default roles', function (): void {
    $roles = $this->atelier->roles()->get()->keyBy(fn ($role) => $role->default_key->value);

    expect($roles->keys()->sort()->values()->all())->toBe(['admin', 'designer', 'finance', 'owner', 'pa'])
        ->and($roles['pa']->name)->toBe('PA')
        ->and($roles['owner']->permissions)->toHaveCount(count(AtelierPermission::cases()));
});

it('keeps money and insights away from the designer and PA roles', function (): void {
    foreach ([DefaultAtelierRole::Designer, DefaultAtelierRole::Pa] as $key) {
        $role = $this->atelier->defaultRole($key);
        expect($role->allows(AtelierPermission::ManageFinance))->toBeFalse()
            ->and($role->allows(AtelierPermission::SeeInsights))->toBeFalse()
            ->and($role->allows(AtelierPermission::ViewOrders))->toBeTrue();
    }

    expect($this->atelier->defaultRole(DefaultAtelierRole::Finance)->allows(AtelierPermission::ManageFinance))->toBeTrue()
        ->and($this->atelier->defaultRole(DefaultAtelierRole::Finance)->allows(AtelierPermission::AssignWork))->toBeFalse();
});

it('makes the creator the only owner', function (): void {
    $ownerRole = $this->atelier->defaultRole(DefaultAtelierRole::Owner);

    expect(OrganizationMember::query()->where('atelier_role_id', $ownerRole->id)->pluck('user_id')->all())
        ->toBe([$this->owner->id]);
});

it('lists the roles with their permissions to members only', function (): void {
    $query = 'query ($id: ID!) { atelierRoles(atelierId: $id) { name permissions isDefault } }';

    $roles = $this->actingAs($this->owner, 'sanctum')
        ->postJson('/graphql', ['query' => $query, 'variables' => ['id' => $this->atelier->id]])
        ->assertJsonMissingPath('errors')
        ->json('data.atelierRoles');

    expect(array_column($roles, 'name'))->toBe(['Owner', 'Admin', 'Finance', 'PA', 'Designer'])
        ->and($roles[4]['permissions'])->toBe(['view_orders', 'see_materials', 'see_comments'])
        ->and($roles[0]['isDefault'])->toBeTrue();

    $stranger = User::factory()->create();
    $this->actingAs($stranger, 'sanctum')
        ->postJson('/graphql', ['query' => $query, 'variables' => ['id' => $this->atelier->id]])
        ->assertJsonPath('errors.0.message', 'You no longer have access to this atelier');
});

describe('custom roles', function (): void {
    beforeEach(function (): void {
        app(FeatureSwitches::class)->update(FeatureKey::AtelierRoles, true);
        $this->member = User::factory()->create();
        roleJoin($this->atelier, $this->member, $this->atelier->defaultRole(DefaultAtelierRole::Designer));
    });

    it('lets the owner create a role and give it to a member, who holds it at once', function (): void {
        $role = rolesGql($this->owner, CREATE_ROLE, [
            'id' => $this->atelier->id,
            'input' => ['name' => '  Senior tailor ', 'permissions' => ['see_materials', 'assign_work']],
        ])->assertJsonMissingPath('errors')->json('data.createAtelierRole');

        expect($role['name'])->toBe('Senior tailor')
            ->and($role['permissions'])->toBe(['assign_work', 'see_materials'])
            ->and($role['isDefault'])->toBeFalse();

        rolesGql($this->owner, SET_MEMBER_ROLE, ['id' => $this->atelier->id, 'userId' => $this->member->id, 'roleId' => $role['id']])
            ->assertJsonPath('data.setAtelierMemberRole', true);

        expect($this->atelier->allows($this->member, AtelierPermission::AssignWork))->toBeTrue()
            ->and($this->atelier->allows($this->member, AtelierPermission::ViewOrders))->toBeFalse();

        $members = rolesGql($this->owner, 'query ($id: ID!) { atelierMembers(atelierId: $id) { userId roleId roleName } }', ['id' => $this->atelier->id])
            ->json('data.atelierMembers');
        expect(collect($members)->firstWhere('userId', $this->member->id))
            ->toMatchArray(['roleId' => $role['id'], 'roleName' => 'Senior tailor']);

        expect(AuditLog::query()->where('subject_id', $this->atelier->id)->pluck('action')->all())
            ->toContain('atelier.role_created', 'atelier.member_role_changed');
    });

    it('applies an edited role to every member with it at once', function (): void {
        $role = customRole($this->atelier, 'Cutter', ['view_orders', 'see_materials']);
        $this->atelier->members()->where('user_id', $this->member->id)->update(['atelier_role_id' => $role->id]);

        rolesGql($this->owner, UPDATE_ROLE, ['id' => $role->id, 'input' => ['name' => 'Cutter', 'permissions' => ['view_orders']]])
            ->assertJsonMissingPath('errors');

        expect($this->atelier->allows($this->member, AtelierPermission::SeeMaterials))->toBeFalse();
        $log = AuditLog::query()->where('action', 'atelier.role_updated')->sole();
        expect($log->metadata['before']['permissions'])->toBe(['view_orders', 'see_materials'])
            ->and($log->metadata['after']['permissions'])->toBe(['view_orders']);
    });

    it('deletes an unused custom role', function (): void {
        $role = customRole($this->atelier, 'Cutter', ['view_orders']);

        rolesGql($this->owner, DELETE_ROLE, ['id' => $role->id])->assertJsonPath('data.deleteAtelierRole', true);

        expect(AtelierRole::query()->find($role->id))->toBeNull()
            ->and(AuditLog::query()->where('action', 'atelier.role_deleted')->exists())->toBeTrue();
    });

    it('refuses to delete a role a member or a pending invite still holds', function (): void {
        $held = customRole($this->atelier, 'Cutter', ['view_orders']);
        $this->atelier->members()->where('user_id', $this->member->id)->update(['atelier_role_id' => $held->id]);
        rolesGql($this->owner, DELETE_ROLE, ['id' => $held->id])
            ->assertJsonPath('errors.0.message', 'Give its members another role first');

        $invited = customRole($this->atelier, 'Finisher', ['view_orders']);
        OrganizationInvitation::create([
            'organization_id' => $this->atelier->id,
            'atelier_role_id' => $invited->id,
            'invited_by' => $this->owner->id,
            'token_hash' => hash('sha256', 'pending-token'),
            'expires_at' => now()->addDay(),
        ]);
        rolesGql($this->owner, DELETE_ROLE, ['id' => $invited->id])
            ->assertJsonPath('errors.0.message', 'Give its members another role first');

        expect(AtelierRole::query()->whereKey([$held->id, $invited->id])->count())->toBe(2);
    });

    it('keeps the default roles read-only', function (): void {
        $designer = $this->atelier->defaultRole(DefaultAtelierRole::Designer);

        rolesGql($this->owner, UPDATE_ROLE, ['id' => $designer->id, 'input' => ['name' => 'Designer', 'permissions' => ['view_orders']]])
            ->assertJsonPath('errors.0.message', "Default roles can't be changed. Create a custom role instead.");
        rolesGql($this->owner, DELETE_ROLE, ['id' => $designer->id])
            ->assertJsonPath('errors.0.message', "Default roles can't be changed. Create a custom role instead.");
    });

    it('refuses a duplicate name, an empty or unknown permission list', function (): void {
        customRole($this->atelier, 'Cutter', ['view_orders']);

        rolesGql($this->owner, CREATE_ROLE, ['id' => $this->atelier->id, 'input' => ['name' => 'cutter', 'permissions' => ['view_orders']]])
            ->assertJsonPath('errors.0.message', 'A role with that name already exists');
        rolesGql($this->owner, CREATE_ROLE, ['id' => $this->atelier->id, 'input' => ['name' => 'Owner', 'permissions' => ['view_orders']]])
            ->assertJsonPath('errors.0.message', 'A role with that name already exists');
        rolesGql($this->owner, CREATE_ROLE, ['id' => $this->atelier->id, 'input' => ['name' => 'Helper', 'permissions' => []]])
            ->assertJsonPath('errors.0.message', 'Pick at least one permission from the list');
        rolesGql($this->owner, CREATE_ROLE, ['id' => $this->atelier->id, 'input' => ['name' => 'Helper', 'permissions' => ['fly']]])
            ->assertJsonPath('errors.0.message', 'Pick at least one permission from the list');
    });

    it('refuses a member without the manage-roles permission', function (): void {
        rolesGql($this->member, CREATE_ROLE, ['id' => $this->atelier->id, 'input' => ['name' => 'Helper', 'permissions' => ['view_orders']]])
            ->assertJsonPath('errors.0.message', "You don't have permission to manage this atelier's roles");
        rolesGql($this->member, SET_MEMBER_ROLE, ['id' => $this->atelier->id, 'userId' => $this->owner->id, 'roleId' => $this->atelier->defaultRole(DefaultAtelierRole::Pa)->id])
            ->assertJsonPath('errors.0.message', "You don't have permission to manage this atelier's members");
    });

    it('never lets a manager raise anyone above themselves', function (): void {
        $manager = User::factory()->create();
        roleJoin($this->atelier, $manager, customRole($this->atelier, 'Manager', ['view_orders', 'manage_members', 'manage_roles']));

        rolesGql($manager, CREATE_ROLE, ['id' => $this->atelier->id, 'input' => ['name' => 'Cashier', 'permissions' => ['manage_finance']]])
            ->assertJsonPath('errors.0.message', "You can't give a permission you don't have");
        rolesGql($manager, SET_MEMBER_ROLE, ['id' => $this->atelier->id, 'userId' => $this->member->id, 'roleId' => $this->atelier->defaultRole(DefaultAtelierRole::Admin)->id])
            ->assertJsonPath('errors.0.message', "You can't give a permission you don't have");
        rolesGql($manager, SET_MEMBER_ROLE, ['id' => $this->atelier->id, 'userId' => $manager->id, 'roleId' => $this->atelier->defaultRole(DefaultAtelierRole::Designer)->id])
            ->assertJsonPath('errors.0.message', "You can't change your own role");
        rolesGql($this->owner, SET_MEMBER_ROLE, ['id' => $this->atelier->id, 'userId' => $this->member->id, 'roleId' => $this->atelier->defaultRole(DefaultAtelierRole::Owner)->id])
            ->assertJsonPath('errors.0.message', 'Role not found');
        rolesGql($manager, SET_MEMBER_ROLE, ['id' => $this->atelier->id, 'userId' => $this->owner->id, 'roleId' => $this->atelier->defaultRole(DefaultAtelierRole::Designer)->id])
            ->assertJsonPath('errors.0.message', "The owner's role can't be changed");

        rolesGql($manager, CREATE_ROLE, ['id' => $this->atelier->id, 'input' => ['name' => 'Viewer', 'permissions' => ['view_orders']]])
            ->assertJsonMissingPath('errors');
    });

    it('shows the viewer the permissions they hold', function (): void {
        $query = 'query ($id: ID!) { atelier(id: $id) { viewerPermissions } }';

        expect(rolesGql($this->member, $query, ['id' => $this->atelier->id])->json('data.atelier.viewerPermissions'))
            ->toBe(['view_orders', 'see_materials', 'see_comments']);
    });

    it('gives the owner every permission', function (): void {
        expect(rolesGql($this->owner, 'query ($id: ID!) { atelier(id: $id) { viewerPermissions } }', ['id' => $this->atelier->id])
            ->json('data.atelier.viewerPermissions'))->toHaveCount(count(AtelierPermission::cases()));
    });

    it('answers a stranger as if the atelier or role did not exist', function (): void {
        $stranger = User::factory()->create();
        $role = customRole($this->atelier, 'Cutter', ['view_orders']);

        rolesGql($stranger, CREATE_ROLE, ['id' => $this->atelier->id, 'input' => ['name' => 'Helper', 'permissions' => ['view_orders']]])
            ->assertJsonPath('errors.0.message', 'You no longer have access to this atelier');
        rolesGql($stranger, DELETE_ROLE, ['id' => $role->id])
            ->assertJsonPath('errors.0.message', 'You no longer have access to this atelier');
    });

    it('refuses role changes while the roles switch is off', function (): void {
        app(FeatureSwitches::class)->update(FeatureKey::AtelierRoles, false);

        rolesGql($this->owner, CREATE_ROLE, ['id' => $this->atelier->id, 'input' => ['name' => 'Helper', 'permissions' => ['view_orders']]])
            ->assertJsonPath('errors.0.message', "This feature isn't available yet");
        expect($this->atelier->roles()->count())->toBe(5);
    });
});

const CREATE_ROLE = 'mutation ($id: ID!, $input: AtelierRoleInput!) { createAtelierRole(atelierId: $id, input: $input) { id name permissions isDefault } }';
const UPDATE_ROLE = 'mutation ($id: ID!, $input: AtelierRoleInput!) { updateAtelierRole(id: $id, input: $input) { id } }';
const DELETE_ROLE = 'mutation ($id: ID!) { deleteAtelierRole(id: $id) }';
const SET_MEMBER_ROLE = 'mutation ($id: ID!, $userId: ID!, $roleId: ID!) { setAtelierMemberRole(atelierId: $id, userId: $userId, roleId: $roleId) }';

function roleJoin(Organization $atelier, User $user, AtelierRole $role): void
{
    OrganizationMember::create([
        'organization_id' => $atelier->id,
        'user_id' => $user->id,
        'atelier_role_id' => $role->id,
        'joined_at' => now(),
    ]);
}

/**
 * @param  list<string>  $permissions
 */
function customRole(Organization $atelier, string $name, array $permissions): AtelierRole
{
    return $atelier->roles()->create(['name' => $name, 'permissions' => $permissions]);
}

function rolesGql(User $user, string $query, array $variables = []): TestResponse
{
    return test()->actingAs($user, 'web')
        ->withHeaders(['Referer' => 'http://localhost:3000/', 'Origin' => 'http://localhost:3000'])
        ->postJson('/graphql', ['query' => $query, 'variables' => $variables]);
}
