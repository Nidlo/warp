<?php

declare(strict_types=1);

use App\Models\User;
use App\Services\Auth\TwoFactorService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Role::firstOrCreate(['name' => 'super-admin', 'guard_name' => 'web']);
    Role::firstOrCreate(['name' => 'finance', 'guard_name' => 'web']);
    Role::firstOrCreate(['name' => 'support', 'guard_name' => 'web']);
    Role::firstOrCreate(['name' => 'moderator', 'guard_name' => 'web']);
});

it('redirects super-admin without 2FA from /admin/users to /admin/profile/2fa', function (): void {
    $admin = User::factory()->create();
    $admin->assignRole('super-admin');

    $this->actingAs($admin)
        ->get('/admin/users')
        ->assertStatus(302)
        ->assertRedirect('/admin/profile/2fa');
});

it('grants super-admin WITH 2FA full access to /admin/users', function (): void {
    $admin = User::factory()->create();
    $admin->assignRole('super-admin');
    $service = app(TwoFactorService::class);
    $service->enable($admin, $service->generateSecret(), $service->generateRecoveryCodes());

    $this->actingAs($admin)
        ->get('/admin/users')
        ->assertSuccessful();
});

it('redirects finance without 2FA from /admin to /admin/profile/2fa', function (): void {
    $admin = User::factory()->create();
    $admin->assignRole('finance');

    $this->actingAs($admin)
        ->get('/admin')
        ->assertStatus(302)
        ->assertRedirect('/admin/profile/2fa');
});

it('does NOT enforce 2FA for support role', function (): void {
    $admin = User::factory()->create();
    $admin->assignRole('support');

    $this->actingAs($admin)
        ->get('/admin')
        ->assertSuccessful();
});

it('does NOT enforce 2FA for moderator role', function (): void {
    $admin = User::factory()->create();
    $admin->assignRole('moderator');

    $this->actingAs($admin)
        ->get('/admin')
        ->assertSuccessful();
});

it('lets unenrolled super-admin reach /admin/profile/2fa to complete enrollment', function (): void {
    $admin = User::factory()->create();
    $admin->assignRole('super-admin');

    $this->actingAs($admin)
        ->get('/admin/profile/2fa')
        ->assertSuccessful();
});
