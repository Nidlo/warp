<?php

declare(strict_types=1);

use App\Filament\Resources\RoleResource;
use App\Filament\Resources\RoleResource\Pages\CreateRole;
use App\Filament\Resources\RoleResource\Pages\EditRole;
use App\Filament\Resources\RoleResource\Pages\ListRoles;
use App\Models\AuditLog;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    foreach (['user.view', 'user.deactivate', 'payment.view', 'refund.issue'] as $name) {
        Permission::firstOrCreate(['name' => $name, 'guard_name' => 'web']);
    }

    $this->superAdminRole = Role::firstOrCreate(['name' => 'super-admin', 'guard_name' => 'web']);

    $support = Role::firstOrCreate(['name' => 'support', 'guard_name' => 'web']);
    $support->syncPermissions(['user.view']);

    $finance = Role::firstOrCreate(['name' => 'finance', 'guard_name' => 'web']);
    $finance->syncPermissions(['payment.view', 'user.view']);

    $moderator = Role::firstOrCreate(['name' => 'moderator', 'guard_name' => 'web']);
    $moderator->syncPermissions(['user.view']);

    $this->admin = User::factory()->create();
    $this->admin->assignRole('super-admin');

    $this->support = User::factory()->create();
    $this->support->assignRole('support');

    $this->finance = User::factory()->create();
    $this->finance->assignRole('finance');

    $this->moderator = User::factory()->create();
    $this->moderator->assignRole('moderator');

    Filament::setCurrentPanel(Filament::getPanel('admin'));
});

// ── List + view (PERM-005 happy path) ──────────────────────────────

it('renders the role list for any privileged role', function (): void {
    foreach ([$this->admin, $this->support, $this->finance, $this->moderator] as $actor) {
        $this->actingAs($actor);

        Livewire\Livewire::test(ListRoles::class)
            ->assertCanSeeTableRecords([$this->superAdminRole]);
    }
});

it('exposes no bulk actions on RoleResource', function (): void {
    expect(RoleResource::table(
        new \Filament\Tables\Table(\Mockery::mock(\Filament\Tables\Contracts\HasTable::class))
    )->getBulkActions())->toBe([]);
});

// ── Create (PERM-005) ──────────────────────────────────────────────

it('creates a role and audit-logs role.created', function (): void {
    $this->actingAs($this->admin);

    Livewire\Livewire::test(CreateRole::class)
        ->fillForm([
            'name' => 'analyst',
            'guard_name' => 'web',
            'permissions' => Permission::query()->where('name', 'user.view')->pluck('id')->toArray(),
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $role = Role::query()->where('name', 'analyst')->first();
    expect($role)->not->toBeNull();
    expect($role->permissions->pluck('name')->all())->toContain('user.view');

    $log = AuditLog::query()->where('action', 'role.created')->first();
    expect($log)->not->toBeNull();
    expect($log->actor_id)->toBe($this->admin->id);
    expect($log->metadata['name'])->toBe('analyst');
    expect($log->metadata['permissions'])->toContain('user.view');
});

// ── Permissions update (PERM-005) ─────────────────────────────────

it('audit-logs role.permissions_updated with added + removed diff', function (): void {
    $this->actingAs($this->admin);
    $analyst = Role::create(['name' => 'analyst', 'guard_name' => 'web']);
    $analyst->syncPermissions(['user.view']);

    $newPermissionIds = Permission::query()
        ->whereIn('name', ['user.view', 'payment.view'])
        ->pluck('id')
        ->toArray();

    Livewire\Livewire::test(EditRole::class, ['record' => $analyst->getKey()])
        ->fillForm([
            'name' => 'analyst',
            'guard_name' => 'web',
            'permissions' => $newPermissionIds,
        ])
        ->call('save')
        ->assertHasNoFormErrors();

    $log = AuditLog::query()->where('action', 'role.permissions_updated')->first();
    expect($log)->not->toBeNull();
    expect($log->metadata['added'])->toBe(['payment.view']);
    expect($log->metadata['removed'])->toBe([]);
});

// ── super-admin lock (PERM-005 critical) ──────────────────────────

it('blocks rename of the super-admin role', function (): void {
    $this->actingAs($this->admin);

    Livewire\Livewire::test(EditRole::class, ['record' => $this->superAdminRole->getKey()])
        ->fillForm([
            'name' => 'godmode',
            'guard_name' => 'web',
        ])
        ->call('save')
        ->assertHasFormErrors(['name']);

    expect(Role::query()->find($this->superAdminRole->id)->name)->toBe('super-admin');

    $log = AuditLog::query()->where('action', 'role.rename_blocked_super_admin')->first();
    expect($log)->not->toBeNull();
    expect($log->metadata['attempted'])->toBe('godmode');
});

it('blocks delete of the super-admin role from the Edit page', function (): void {
    $this->actingAs($this->admin);

    Livewire\Livewire::test(EditRole::class, ['record' => $this->superAdminRole->getKey()])
        ->callAction('delete');

    // Role still exists.
    expect(Role::query()->where('name', 'super-admin')->exists())->toBeTrue();

    $log = AuditLog::query()->where('action', 'role.delete_blocked_super_admin')->first();
    expect($log)->not->toBeNull();
});

// ── Permission gates ──────────────────────────────────────────────

it('grants role mutations only to super-admin (Policy)', function (): void {
    expect($this->support->can('create', Role::class))->toBeFalse();
    expect($this->finance->can('create', Role::class))->toBeFalse();
    expect($this->moderator->can('create', Role::class))->toBeFalse();
    expect($this->admin->can('create', Role::class))->toBeTrue();

    expect($this->support->can('update', $this->superAdminRole))->toBeFalse();
    expect($this->admin->can('update', $this->superAdminRole))->toBeTrue();

    expect($this->support->can('delete', $this->superAdminRole))->toBeFalse();
    expect($this->admin->can('delete', $this->superAdminRole))->toBeTrue();
});

it('grants role view to all privileged roles', function (): void {
    expect($this->support->can('viewAny', Role::class))->toBeTrue();
    expect($this->finance->can('viewAny', Role::class))->toBeTrue();
    expect($this->moderator->can('viewAny', Role::class))->toBeTrue();
});

it('flags the role name as required on create', function (): void {
    $this->actingAs($this->admin);

    Livewire\Livewire::test(CreateRole::class)
        ->fillForm(['name' => null, 'guard_name' => 'web'])
        ->call('create')
        ->assertHasFormErrors(['name' => 'required']);
});
