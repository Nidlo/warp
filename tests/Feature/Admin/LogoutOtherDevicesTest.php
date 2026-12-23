<?php

declare(strict_types=1);

use App\Http\Middleware\EnsureSessionIsValid;
use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Role::firstOrCreate(['name' => 'super-admin', 'guard_name' => 'web']);

    $this->admin = User::factory()->create();
    $this->admin->assignRole('super-admin');
});

it('revokes all Sanctum tokens when called via web session (no current bearer)', function (): void {
    $this->admin->createToken('phone');
    $this->admin->createToken('laptop');

    expect($this->admin->tokens()->count())->toBe(2);

    // Session-auth path: no currentAccessToken, so ALL tokens get revoked.
    // The Sanctum-bearer-preservation branch is only hit when an admin
    // calls this from a SPA carrying an Authorization header.
    $this->actingAs($this->admin)
        ->post('/admin/security/logout-other-devices')
        ->assertStatus(302);

    expect($this->admin->tokens()->count())->toBe(0);
});

it('signs out other browser sessions but preserves the current one', function (): void {
    $this->actingAs($this->admin)
        ->withSession([EnsureSessionIsValid::GENERATION_KEY => 0])
        ->post('/admin/security/logout-other-devices')
        ->assertStatus(302);

    // Sessions still stamped with generation 0 (other devices) are now stale;
    // the current one was re-stamped with the new generation.
    expect($this->admin->fresh()->session_generation)->toBe(1);
    expect(session(EnsureSessionIsValid::GENERATION_KEY))->toBe(1);
});

it('audit-logs admin.logout_other_devices with the revoked token count', function (): void {
    $this->admin->createToken('phone');

    $this->actingAs($this->admin)
        ->post('/admin/security/logout-other-devices')
        ->assertStatus(302);

    $log = AuditLog::query()->where('action', 'admin.logout_other_devices')->first();
    expect($log)->not->toBeNull();
    expect($log->actor_id)->toBe($this->admin->id);
    expect($log->metadata)->toBe(['tokens_revoked' => 1]);
});

it('blocks unauthenticated POSTs (redirect or 401)', function (): void {
    $response = $this->post('/admin/security/logout-other-devices');

    // The auth middleware bounces unauthenticated callers - exact status
    // depends on the app's redirect-to-login binding (302 in browser, 401
    // for JSON-y clients). The point is: not 200/204.
    expect($response->status())->toBeIn([302, 401, 419]);
});
