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
    $svc = app(TwoFactorService::class);
    $svc->enable($this->admin, $svc->generateSecret(), $svc->generateRecoveryCodes());

    $this->target = User::factory()->client()->create();
});

function startImpersonation(object $test): string
{
    $location = $test->actingAs($test->admin, 'admin')
        ->post("/admin/impersonate/{$test->target->id}")
        ->assertStatus(302)
        ->headers->get('Location');

    expect($location)->toContain('/impersonation/enter/');

    return (string) $location;
}

it('issues a single-use link and audit-logs the start without touching the admin session', function (): void {
    startImpersonation($this);

    expect(auth('admin')->id())->toBe($this->admin->id)
        ->and(auth('web')->check())->toBeFalse();

    $log = AuditLog::query()->where('action', 'admin.impersonation_started')->sole();
    expect($log->actor_id)->toBe($this->admin->id)
        ->and($log->subject_id)->toBe($this->target->id);
});

it('signs the app session in as the user when the link is opened', function (): void {
    $link = startImpersonation($this);
    auth('admin')->logout();

    $this->get($link)->assertRedirect(config('app.frontend_url'));

    expect(auth('web')->id())->toBe($this->target->id)
        ->and(auth('web')->user()->isImpersonated())->toBeTrue()
        ->and(session('impersonation_admin_email'))->toBe($this->admin->email);
});

it('refuses a link that was already used', function (): void {
    $link = startImpersonation($this);
    $this->get($link)->assertRedirect();
    auth('web')->logout();

    $this->get($link)->assertStatus(403);
    expect(auth('web')->check())->toBeFalse();
});

it('refuses a link that has expired', function (): void {
    $link = startImpersonation($this);

    $this->travel(3)->minutes();

    $this->get($link)->assertStatus(403);
});

it('blocks a non-super-admin (support) from starting impersonation with 403', function (): void {
    $support = User::factory()->create();
    $support->assignRole('support');

    $this->actingAs($support, 'admin')
        ->post("/admin/impersonate/{$this->target->id}")
        ->assertStatus(403);

    expect(AuditLog::query()->where('action', 'admin.impersonation_started')->exists())->toBeFalse();
});

it('blocks impersonating self, another admin or a suspended user with 422', function (string $who): void {
    $subject = match ($who) {
        'self' => $this->admin,
        'admin' => tap(User::factory()->create(), fn (User $u) => $u->assignRole('finance')),
        'suspended' => User::factory()->client()->create(['deactivated_at' => now()]),
    };

    $this->actingAs($this->admin, 'admin')
        ->post("/admin/impersonate/{$subject->id}")
        ->assertStatus(422);
})->with(['self', 'admin', 'suspended']);

it('stops only the app session and audit-logs the admin as actor with elapsed minutes', function (): void {
    $link = startImpersonation($this);
    $this->get($link);
    session(['impersonation_started_at' => now()->subMinutes(7)->getTimestamp()]);

    $this->post('/impersonation/stop')->assertRedirect(url('/admin/users/'.$this->target->id));

    expect(auth('web')->check())->toBeFalse();

    $stopLog = AuditLog::query()->where('action', 'admin.impersonation_stopped')->sole();
    expect($stopLog->actor_id)->toBe($this->admin->id)
        ->and($stopLog->metadata['target_id'])->toBe($this->target->id)
        ->and($stopLog->metadata['elapsed_minutes'])->toBe(7);
});

it('is a no-op stop when no impersonation is active', function (): void {
    $this->actingAs($this->target, 'web')
        ->post('/impersonation/stop')
        ->assertRedirect(config('app.frontend_url'));

    expect(auth('web')->id())->toBe($this->target->id);
    expect(AuditLog::query()->where('action', 'admin.impersonation_stopped')->exists())->toBeFalse();
});

it('exposes isImpersonated and impersonatorEmail on me during impersonation', function (): void {
    $link = startImpersonation($this);
    $this->get($link);

    $payload = $this->postJson('/graphql', [
        'query' => 'query { me { id isImpersonated impersonatorEmail } }',
    ])->json('data.me');

    expect($payload['id'])->toBe($this->target->id)
        ->and($payload['isImpersonated'])->toBeTrue()
        ->and($payload['impersonatorEmail'])->toBe($this->admin->email);
});

it('returns isImpersonated=false and null impersonatorEmail when not impersonating', function (): void {
    $payload = $this->actingAs($this->target, 'web')->postJson('/graphql', [
        'query' => 'query { me { id isImpersonated impersonatorEmail } }',
    ])->json('data.me');

    expect($payload['isImpersonated'])->toBeFalse()
        ->and($payload['impersonatorEmail'])->toBeNull();
});
