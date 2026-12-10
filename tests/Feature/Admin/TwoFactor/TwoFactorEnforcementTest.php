<?php

declare(strict_types=1);

/*
 * QA-AD-AUTH-004 (rev) - File originally asserted hard enforcement of
 * 2FA via the EnforceTwoFactor middleware (redirect to /admin/profile/2fa
 * for any super-admin/finance without 2FA). That policy was rewritten on
 * 2026-05-12 - second factor is now opt-in via TOTP / Email OTP / SMS
 * OTP with a soft banner. The tests below pin the NEW behaviour:
 *
 *   - admin without ANY second factor can access /admin freely
 *   - the suggestion banner partial renders on the page
 *   - admins with at least one method enabled still see no banner
 *   - support / moderator are unaffected (the old policy already exempted
 *     them; same here)
 */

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

it('lets a super-admin without any second factor access /admin/users (no hard enforcement)', function (): void {
    $admin = User::factory()->create();
    $admin->assignRole('super-admin');

    $this->actingAs($admin)
        ->get('/admin/users')
        ->assertSuccessful();
});

it('renders the soft suggestion banner when no second factor is configured', function (): void {
    $admin = User::factory()->create();
    $admin->assignRole('super-admin');

    $this->actingAs($admin)
        ->get('/admin')
        ->assertSuccessful()
        ->assertSee('Your admin account has no second factor', false);
});

it('hides the suggestion banner once any second factor is enabled', function (): void {
    $admin = User::factory()->create();
    $admin->assignRole('super-admin');
    $service = app(TwoFactorService::class);
    $service->enable($admin, $service->generateSecret(), $service->generateRecoveryCodes());

    $this->actingAs($admin)
        ->get('/admin')
        ->assertSuccessful()
        ->assertDontSee('Your admin account has no second factor', false);
});

it('lets finance without 2FA reach /admin (no hard enforcement)', function (): void {
    $admin = User::factory()->create();
    $admin->assignRole('finance');

    $this->actingAs($admin)
        ->get('/admin')
        ->assertSuccessful();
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

it('lets any admin reach /admin/profile/2fa to opt into a method', function (): void {
    $admin = User::factory()->create();
    $admin->assignRole('super-admin');

    $this->actingAs($admin)
        ->get('/admin/profile/2fa')
        ->assertSuccessful();
});
