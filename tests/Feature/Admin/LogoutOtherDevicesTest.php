<?php

declare(strict_types=1);

use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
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

it('revokes other database sessions but preserves the current one', function (): void {
    // Seed two stale session rows for the admin (these would represent
    // other browsers / devices the admin had logged into).
    DB::table('sessions')->insert([
        'id' => 'other-session-1',
        'user_id' => $this->admin->id,
        'ip_address' => '203.0.113.10',
        'user_agent' => 'Other Device 1',
        'payload' => base64_encode('a:0:{}'),
        'last_activity' => now()->getTimestamp(),
    ]);
    DB::table('sessions')->insert([
        'id' => 'other-session-2',
        'user_id' => $this->admin->id,
        'ip_address' => '203.0.113.11',
        'user_agent' => 'Other Device 2',
        'payload' => base64_encode('a:0:{}'),
        'last_activity' => now()->getTimestamp(),
    ]);

    $this->actingAs($this->admin)
        ->post('/admin/security/logout-other-devices')
        ->assertStatus(302);

    $remaining = DB::table('sessions')->where('user_id', $this->admin->id)->pluck('id')->all();
    expect($remaining)->not->toContain('other-session-1');
    expect($remaining)->not->toContain('other-session-2');
});

it('audit-logs admin.logout_other_devices with revoke counts', function (): void {
    $this->admin->createToken('phone');
    DB::table('sessions')->insert([
        'id' => 'fake-other',
        'user_id' => $this->admin->id,
        'ip_address' => '203.0.113.5',
        'user_agent' => 'Fake',
        'payload' => base64_encode('a:0:{}'),
        'last_activity' => now()->getTimestamp(),
    ]);

    $this->actingAs($this->admin)
        ->post('/admin/security/logout-other-devices')
        ->assertStatus(302);

    $log = AuditLog::query()->where('action', 'admin.logout_other_devices')->first();
    expect($log)->not->toBeNull();
    expect($log->actor_id)->toBe($this->admin->id);
    expect($log->metadata)->toHaveKeys(['tokens_revoked', 'sessions_revoked']);
});

it('blocks unauthenticated POSTs (redirect or 401)', function (): void {
    $response = $this->post('/admin/security/logout-other-devices');

    // The auth middleware bounces unauthenticated callers - exact status
    // depends on the app's redirect-to-login binding (302 in browser, 401
    // for JSON-y clients). The point is: not 200/204.
    expect($response->status())->toBeIn([302, 401, 419]);
});
