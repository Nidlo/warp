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
