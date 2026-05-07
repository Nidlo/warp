<?php

declare(strict_types=1);

use App\Models\AuditLog;
use App\Models\User;
use App\Services\Auth\TwoFactorService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Role::firstOrCreate(['name' => 'super-admin', 'guard_name' => 'web']);
    Role::firstOrCreate(['name' => 'support', 'guard_name' => 'web']);
    Role::firstOrCreate(['name' => 'finance', 'guard_name' => 'web']);

    $this->admin = User::factory()->create();
    $this->admin->assignRole('super-admin');
    // EnforceTwoFactor would otherwise bounce super-admin to /admin/profile/2fa
    // before our route is reached.
    $svc = app(TwoFactorService::class);
    $svc->enable($this->admin, $svc->generateSecret(), $svc->generateRecoveryCodes());

    $this->target = User::factory()->client()->create();
});

it('lets a super-admin start impersonation, switches the auth, and audit-logs started', function (): void {
    $this->actingAs($this->admin)
        ->post("/admin/impersonate/{$this->target->id}")
        ->assertStatus(302)
        ->assertRedirect(config('app.frontend_url'));

    // After redirect we're acting as the target.
    expect(auth()->id())->toBe($this->target->id);
    expect(auth()->user()->isImpersonated())->toBeTrue();

    $log = AuditLog::query()->where('action', 'admin.impersonation_started')->first();
    expect($log)->not->toBeNull();
    expect($log->actor_id)->toBe($this->admin->id);
    expect($log->subject_id)->toBe($this->target->id);
    expect($log->metadata['target_email'])->toBe($this->target->email);
});

it('blocks a non-super-admin (support) from starting impersonation with 403', function (): void {
    $support = User::factory()->create();
    $support->assignRole('support');

    $this->actingAs($support)
        ->post("/admin/impersonate/{$this->target->id}")
        ->assertStatus(403);

    expect(AuditLog::query()->where('action', 'admin.impersonation_started')->exists())->toBeFalse();
});

it('blocks impersonating self with 422', function (): void {
    $this->actingAs($this->admin)
        ->post("/admin/impersonate/{$this->admin->id}")
        ->assertStatus(422);

    expect(auth()->user()->isImpersonated())->toBeFalse();
});

it('blocks impersonating another admin (canBeImpersonated=false) with 422', function (): void {
    $otherAdmin = User::factory()->create();
    $otherAdmin->assignRole('finance');

    $this->actingAs($this->admin)
        ->post("/admin/impersonate/{$otherAdmin->id}")
        ->assertStatus(422);
});

it('blocks impersonating a deactivated user with 422', function (): void {
    $suspended = User::factory()->client()->create(['deactivated_at' => now()]);

    $this->actingAs($this->admin)
        ->post("/admin/impersonate/{$suspended->id}")
        ->assertStatus(422);
});

it('returns to the original admin on stop and audit-logs stopped with elapsed minutes', function (): void {
    $this->actingAs($this->admin)
        ->post("/admin/impersonate/{$this->target->id}")
        ->assertStatus(302);

    expect(auth()->id())->toBe($this->target->id);

    // Walk the clock forward 7 minutes so elapsed_minutes is non-zero.
    session(['impersonation_started_at' => now()->subMinutes(7)->getTimestamp()]);

    $this->post('/admin/impersonate-stop')
        ->assertStatus(302)
        ->assertRedirect('/admin');

    expect(auth()->id())->toBe($this->admin->id);
    expect(auth()->user()->isImpersonated())->toBeFalse();

    $stopLog = AuditLog::query()->where('action', 'admin.impersonation_stopped')->first();
    expect($stopLog)->not->toBeNull();
    expect($stopLog->actor_id)->toBe($this->admin->id);
    expect($stopLog->metadata['target_id'])->toBe($this->target->id);
    expect($stopLog->metadata['elapsed_minutes'])->toBe(7);
});

it('is a no-op stop when no impersonation is active', function (): void {
    $this->actingAs($this->admin)
        ->post('/admin/impersonate-stop')
        ->assertStatus(302)
        ->assertRedirect('/admin');

    expect(AuditLog::query()->where('action', 'admin.impersonation_stopped')->exists())->toBeFalse();
});

it('syncs the session password_hash to the impersonated user (prevents AuthenticateSession 419 on next request)', function (): void {
    $this->actingAs($this->admin)
        ->post("/admin/impersonate/{$this->target->id}");

    // After impersonate, the session's password_hash_<guard> key must
    // match the IMPERSONATED user's getAuthPassword() — otherwise
    // Filament's AuthenticateSession middleware logs the user out on
    // the next request and the operator sees the 419 page-expired error.
    $sessionHash = session('password_hash_'.config('auth.defaults.guard'));
    expect($sessionHash)->not->toBeNull();
    expect($sessionHash)->toBe($this->target->fresh()->getAuthPassword());
});

it('restores the admin password_hash to the session on stop', function (): void {
    $this->actingAs($this->admin)
        ->post("/admin/impersonate/{$this->target->id}");

    $this->post('/admin/impersonate-stop');

    $sessionHash = session('password_hash_'.config('auth.defaults.guard'));
    expect($sessionHash)->toBe($this->admin->fresh()->getAuthPassword());
});

it('stashes the admin email in the session at start so the FE banner can show it', function (): void {
    $this->actingAs($this->admin)
        ->post("/admin/impersonate/{$this->target->id}");

    expect(session('impersonation_admin_email'))->toBe($this->admin->email);
});

it('exposes isImpersonated=true and impersonatorEmail on the me GraphQL query during impersonation', function (): void {
    $this->actingAs($this->admin)
        ->post("/admin/impersonate/{$this->target->id}");

    // Now logged in as $this->target. The session is the same, so the
    // PWA's `me` query against /graphql returns the impersonated user
    // with the new boolean + admin email surfaced for the banner.
    $response = $this->postJson('/graphql', [
        'query' => 'query { me { id email isImpersonated impersonatorEmail } }',
    ]);

    $response->assertSuccessful();
    $payload = $response->json('data.me');
    expect($payload['id'])->toBe($this->target->id);
    expect($payload['isImpersonated'])->toBeTrue();
    expect($payload['impersonatorEmail'])->toBe($this->admin->email);
});

it('returns isImpersonated=false and null impersonatorEmail when not impersonating', function (): void {
    $response = $this->actingAs($this->admin)->postJson('/graphql', [
        'query' => 'query { me { id isImpersonated impersonatorEmail } }',
    ]);

    $response->assertSuccessful();
    $payload = $response->json('data.me');
    expect($payload['isImpersonated'])->toBeFalse();
    expect($payload['impersonatorEmail'])->toBeNull();
});

it('the redirect-impersonated-from-admin middleware reroutes when isImpersonated', function (): void {
    // Direct middleware unit-style assertion — the integration path
    // (actingAs → POST impersonate → GET /admin) loses session state
    // between requests in the test runtime, so we exercise the
    // middleware itself with a hand-built impersonating User stub.
    $stub = new class extends User
    {
        public function isImpersonated(): bool
        {
            return true;
        }
    };

    $request = \Illuminate\Http\Request::create('/admin');
    $request->setUserResolver(fn () => $stub);

    $response = (new \App\Http\Middleware\RedirectImpersonatedFromAdmin)
        ->handle($request, fn () => response('should-not-get-here', 200));

    expect($response->getStatusCode())->toBe(302);
    expect($response->headers->get('Location'))->toBe('/admin/impersonate-stop');
});
