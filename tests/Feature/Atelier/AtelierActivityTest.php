<?php

declare(strict_types=1);

use App\Enums\DefaultAtelierRole;
use App\Enums\FeatureKey;
use App\Models\AtelierRole;
use App\Models\AuditLog;
use App\Models\DesignerProfile;
use App\Models\Organization;
use App\Models\OrganizationMember;
use App\Models\User;
use App\Services\Atelier\AtelierRoleService;
use App\Services\Atelier\AtelierService;
use App\Services\FeatureSwitches;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

uses(RefreshDatabase::class);

const ACTIVITY = 'query ($id: ID!) { atelierActivity(atelierId: $id) { id action actorName memberName oldRole newRole roleName permission allowed orderId createdAt } }';

beforeEach(function (): void {
    app(FeatureSwitches::class)->update(FeatureKey::Ateliers, true);
    app(FeatureSwitches::class)->update(FeatureKey::AtelierRoles, true);
    $this->owner = User::factory()->designer()->create(['first_name' => 'Ama', 'last_name' => 'Owusu']);
    DesignerProfile::factory()->create(['user_id' => $this->owner->id]);
    $this->atelier = app(AtelierService::class)->create($this->owner, ['name' => 'Kente House']);
    $this->member = User::factory()->create(['first_name' => 'Kofi', 'last_name' => 'Mensah']);
    activityJoin($this->atelier, $this->member, $this->atelier->defaultRole(DefaultAtelierRole::Designer));
});

it('writes one row with both role names for each role change', function (): void {
    $pa = $this->atelier->defaultRole(DefaultAtelierRole::Pa);
    app(AtelierRoleService::class)->setMemberRole($this->atelier, $this->owner, $this->member->id, $pa->id);

    $rows = AuditLog::query()->where('action', 'atelier.member_role_changed')->get();

    expect($rows)->toHaveCount(1)
        ->and($rows[0]->metadata['before_name'])->toBe('Designer')
        ->and($rows[0]->metadata['after_name'])->toBe('PA');
});

it('shows the owner who changed whose role, from what to what, and when', function (): void {
    $pa = $this->atelier->defaultRole(DefaultAtelierRole::Pa);
    app(AtelierRoleService::class)->setMemberRole($this->atelier, $this->owner, $this->member->id, $pa->id);

    $row = collect(activity($this->owner, $this->atelier)->assertJsonMissingPath('errors')->json('data.atelierActivity'))
        ->firstWhere('action', 'member_role_changed');

    expect($row['actorName'])->toBe('Ama Owusu')
        ->and($row['memberName'])->toBe('Kofi Mensah')
        ->and($row['oldRole'])->toBe('Designer')
        ->and($row['newRole'])->toBe('PA')
        ->and($row['createdAt'])->not->toBeNull();
});

it('keeps a deleted role name in the log', function (): void {
    $service = app(AtelierRoleService::class);
    $cutter = $service->create($this->atelier, $this->owner, ['name' => 'Cutter', 'permissions' => ['view_orders']]);
    $service->setMemberRole($this->atelier, $this->owner, $this->member->id, $cutter->id);
    $service->setMemberRole($this->atelier, $this->owner, $this->member->id, $this->atelier->defaultRole(DefaultAtelierRole::Pa)->id);
    $service->delete($cutter, $this->owner);

    $rows = collect(activity($this->owner, $this->atelier)->assertJsonMissingPath('errors')->json('data.atelierActivity'));

    expect($rows->where('action', 'member_role_changed')->pluck('oldRole')->all())->toContain('Cutter')
        ->and($rows->firstWhere('action', 'role_deleted')['roleName'])->toBe('Cutter')
        ->and($rows->firstWhere('action', 'role_created')['roleName'])->toBe('Cutter');
});

it('lets a member with the Admin role read the log', function (): void {
    $admin = User::factory()->create();
    activityJoin($this->atelier, $admin, $this->atelier->defaultRole(DefaultAtelierRole::Admin));

    activity($admin, $this->atelier)->assertJsonMissingPath('errors');
});

it('refuses a member who manages neither members nor roles', function (): void {
    activity($this->member, $this->atelier)
        ->assertJsonPath('errors.0.message', "You don't have permission to see this atelier's activity");
});

it('refuses someone outside the atelier', function (): void {
    activity(User::factory()->create(), $this->atelier)
        ->assertJsonPath('errors.0.message', 'You no longer have access to this atelier');
});

it('shows only this atelier and only access changes', function (): void {
    $otherOwner = User::factory()->designer()->create();
    DesignerProfile::factory()->create(['user_id' => $otherOwner->id]);
    $other = app(AtelierService::class)->create($otherOwner, ['name' => 'Other House']);
    app(AtelierRoleService::class)->create($other, $otherOwner, ['name' => 'Elsewhere', 'permissions' => ['view_orders']]);
    app(AtelierService::class)->log('atelier.updated', $this->owner, $this->atelier, []);

    $rows = activity($this->owner, $this->atelier)->assertJsonMissingPath('errors')->json('data.atelierActivity');

    expect(array_column($rows, 'roleName'))->not->toContain('Elsewhere')
        ->and(array_column($rows, 'action'))->not->toContain('updated');
});

it('is refused while atelier roles are switched off', function (): void {
    app(FeatureSwitches::class)->update(FeatureKey::AtelierRoles, false);

    activity($this->owner, $this->atelier)
        ->assertJsonPath('errors.0.message', "This feature isn't available yet");
});

it('offers no way to change or delete log rows', function (): void {
    $fields = $this->actingAs($this->owner, 'sanctum')
        ->postJson('/graphql', ['query' => '{ __schema { mutationType { fields { name } } } }'])
        ->json('data.__schema.mutationType.fields');

    expect(collect($fields)->pluck('name')->filter(fn (string $name): bool => (bool) preg_match('/activity|audit/i', $name))->all())
        ->toBe([]);
});

it('reads members in one query however many rows there are', function (): void {
    $count = function (): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        activity($this->owner, $this->atelier)->assertJsonMissingPath('errors');

        return count(DB::getQueryLog());
    };

    app(AtelierService::class)->log('atelier.member_removed', $this->owner, $this->atelier, ['user_id' => $this->member->id]);
    $count();
    $one = $count();

    foreach (range(1, 9) as $i) {
        $user = User::factory()->create();
        app(AtelierService::class)->log('atelier.member_removed', $this->owner, $this->atelier, ['user_id' => $user->id]);
    }

    expect($count())->toBe($one);
});

function activity(User $viewer, Organization $atelier): TestResponse
{
    return test()->actingAs($viewer, 'sanctum')
        ->postJson('/graphql', ['query' => ACTIVITY, 'variables' => ['id' => $atelier->id]]);
}

function activityJoin(Organization $atelier, User $user, AtelierRole $role): void
{
    OrganizationMember::create([
        'organization_id' => $atelier->id,
        'user_id' => $user->id,
        'atelier_role_id' => $role->id,
        'joined_at' => now(),
    ]);
}
