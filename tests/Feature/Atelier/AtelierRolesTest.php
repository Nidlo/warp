<?php

declare(strict_types=1);

use App\Enums\AtelierPermission;
use App\Enums\DefaultAtelierRole;
use App\Enums\FeatureKey;
use App\Models\DesignerProfile;
use App\Models\OrganizationMember;
use App\Models\User;
use App\Services\Atelier\AtelierService;
use App\Services\FeatureSwitches;
use Illuminate\Foundation\Testing\RefreshDatabase;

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
