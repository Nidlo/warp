<?php

declare(strict_types=1);

use App\Models\User;
use App\Services\Auth\TwoFactorService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Role::firstOrCreate(['name' => 'super-admin', 'guard_name' => 'web']);
    Role::firstOrCreate(['name' => 'support', 'guard_name' => 'web']);

    $this->admin = User::factory()->create();
    $this->admin->assignRole('super-admin');
    // 2FA is enforced for super-admin; enrol so we exercise the reauth path
    // rather than getting bounced to /admin/profile/2fa.
    $svc = app(TwoFactorService::class);
    $svc->enable($this->admin, $svc->generateSecret(), $svc->generateRecoveryCodes());
});

it('stamps admin_last_activity_at on the first authenticated panel request', function (): void {
    $this->actingAs($this->admin)
        ->get('/admin')
        ->assertSuccessful();

    expect(session('admin_last_activity_at'))->toBeInt();
});

it('updates the activity stamp on each subsequent request within the window', function (): void {
    $this->actingAs($this->admin)->get('/admin')->assertSuccessful();
    $first = session('admin_last_activity_at');

    // Walk the clock forward 5 minutes (well under the 30-min idle window).
    $this->travel(5)->minutes();

    $this->actingAs($this->admin)->get('/admin')->assertSuccessful();
    $second = session('admin_last_activity_at');

    expect($second)->toBeGreaterThan($first);
});

it('forces re-login with a redirect to /admin/login after the idle window elapses', function (): void {
    $this->actingAs($this->admin)->get('/admin')->assertSuccessful();

    // Simulate the admin walking away past the configured idle window by
    // rewriting the stamp directly (travel() also affects now() comparisons
    // inside the middleware, but rewriting the stamp is the surgical
    // isolation). Window is 24h (1440 min) - push to 25h to be safely past.
    session(['admin_last_activity_at' => now()->subMinutes(1500)->getTimestamp()]);

    $this->actingAs($this->admin)
        ->get('/admin')
        ->assertStatus(302)
        ->assertRedirect('/admin/login');
});

it('invalidates the session on idle expiry (admin_last_activity_at wiped)', function (): void {
    $this->actingAs($this->admin)->get('/admin');
    session(['admin_last_activity_at' => now()->subMinutes(1500)->getTimestamp()]);

    $this->actingAs($this->admin)->get('/admin');

    // After invalidate(), the activity stamp is gone (session was rotated).
    expect(session('admin_last_activity_at'))->toBeNull();
});

it('does not bounce to login when hitting /admin/login itself (no auth, exempt path)', function (): void {
    $this->get('/admin/login')->assertSuccessful();
});

it('does not bounce when hitting /admin/password-reset/request (exempt path)', function (): void {
    $this->get('/admin/password-reset/request')->assertSuccessful();
});

it('does not enforce idle timeout for unauthenticated requests', function (): void {
    // Without a user, there is no admin session to expire - the middleware
    // is a no-op and the next handler (which redirects unauthenticated
    // requests to login) takes over.
    $this->get('/admin')
        ->assertStatus(302)
        ->assertRedirect('/admin/login');
});
