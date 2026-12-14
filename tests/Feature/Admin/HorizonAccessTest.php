<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Horizon\Horizon;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Permission::firstOrCreate(['name' => 'settings.view', 'guard_name' => 'web']);
    Role::firstOrCreate(['name' => 'support', 'guard_name' => 'web']);
    Role::firstOrCreate(['name' => 'ops', 'guard_name' => 'web'])->syncPermissions(['settings.view']);
});

it('lets an admin with settings access open horizon through the admin guard', function () {
    $admin = User::factory()->create();
    $admin->assignRole('ops');

    $this->actingAs($admin, 'admin');

    expect(Horizon::check(request()))->toBeTrue();
});

it('refuses an admin without settings access', function () {
    $support = User::factory()->create();
    $support->assignRole('support');

    $this->actingAs($support, 'admin');

    expect(Horizon::check(request()))->toBeFalse();
});

it('refuses a marketplace session even with the permission', function () {
    $user = User::factory()->create();
    $user->assignRole('ops');

    $this->actingAs($user, 'web');

    expect(Horizon::check(request()))->toBeFalse();
});

it('refuses a guest, including in the local environment', function () {
    app()->detectEnvironment(fn () => 'local');

    expect(Horizon::check(request()))->toBeFalse();
});

it('refuses a suspended admin', function () {
    $admin = User::factory()->create(['deactivated_at' => now()]);
    $admin->assignRole('ops');

    $this->actingAs($admin, 'admin');

    expect(Horizon::check(request()))->toBeFalse();
});
