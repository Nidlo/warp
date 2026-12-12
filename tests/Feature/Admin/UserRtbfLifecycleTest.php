<?php

declare(strict_types=1);

use App\Filament\Resources\UserResource\Pages\ViewUser;
use App\Models\AuditLog;
use App\Models\User;
use App\Services\Auth\AuthService;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    foreach (['user.view', 'user.deactivate', 'user.impersonate'] as $name) {
        Permission::firstOrCreate(['name' => $name, 'guard_name' => 'web']);
    }

    Role::firstOrCreate(['name' => 'super-admin', 'guard_name' => 'web']);
    $support = Role::firstOrCreate(['name' => 'support', 'guard_name' => 'web']);
    $support->syncPermissions(['user.view', 'user.deactivate']);

    $this->admin = User::factory()->create();
    $this->admin->assignRole('super-admin');

    $this->support = User::factory()->create();
    $this->support->assignRole('support');

    Filament::setCurrentPanel(Filament::getPanel('admin'));
});

// ── Restore action (UI undo for accidental RTBF) ──────────────────

it('restores a soft-deleted user via the Restore action and audit-logs the reversal', function (): void {
    $target = User::factory()->client()->create();
    $target->delete(); // simulate prior RTBF

    expect(User::query()->find($target->id))->toBeNull(); // hidden by SoftDeletes
    expect(User::withTrashed()->find($target->id))->not->toBeNull();

    $this->actingAs($this->admin);

    Livewire\Livewire::test(ViewUser::class, ['record' => $target->getKey()])
        ->callAction('restore', data: [
            'reason' => 'User retracted GDPR request via support ticket #456 dated 2026-05-04, identity re-verified.',
        ]);

    expect(User::query()->find($target->id))->not->toBeNull();
    expect($target->fresh()->deleted_at)->toBeNull();

    $log = AuditLog::query()->where('action', 'user.rtbf_restored')->first();
    expect($log)->not->toBeNull();
    expect($log->actor_id)->toBe($this->admin->id);
    expect($log->subject_id)->toBe($target->id);
    expect($log->metadata['reason'])->toContain('retracted');
});

it('hides Restore action when user is not soft-deleted', function (): void {
    $target = User::factory()->client()->create();

    $this->actingAs($this->admin);

    Livewire\Livewire::test(ViewUser::class, ['record' => $target->getKey()])
        ->assertActionHidden('restore');
});

it('Policy denies Restore to non-super-admin', function (): void {
    $target = User::factory()->client()->create();
    $target->delete();

    expect($this->support->can('restore', $target))->toBeFalse();
    expect($this->admin->can('restore', $target))->toBeTrue();
});

// ── Re-registration during the recovery window ────────────────────

it('returns a pending-restore result when the phone belongs to a soft-deleted user inside the recovery window', function (): void {
    $rtbfd = User::factory()->client()->create(['phone' => '+233244999000']);
    $rtbfd->delete();

    $result = app(AuthService::class)->findOrCreateByPhone('+233244999000');

    expect($result['pending_restore'])->toBeTrue();
    expect($result['is_new'])->toBeFalse();
    expect($result['user']->id)->toBe($rtbfd->id);
    expect($result['user']->trashed())->toBeTrue();
});

it('refuses social-login email signup when the email belongs to a soft-deleted user', function (): void {
    $rtbfd = User::factory()->client()->create([
        'email' => 'rtbfd@example.test',
        'google_id' => null,
    ]);
    $rtbfd->delete();

    expect(fn () => app(AuthService::class)->findOrCreateBySocialProvider(
        provider: 'google',
        providerId: 'GOOGLE-NEW-12345',
        email: 'rtbfd@example.test',
        firstName: 'New',
        lastName: 'User',
    ))->toThrow(ValidationException::class, 'This account was deleted');
});

it('allows phone re-registration after the account is anonymised', function (): void {
    $rtbfd = User::factory()->client()->create(['phone' => '+233244888000']);
    $rtbfd->delete();
    app(App\Services\Auth\AccountAnonymizer::class)->anonymize($rtbfd); // the 30-day cron firing

    $result = app(AuthService::class)->findOrCreateByPhone('+233244888000');

    expect($result['is_new'])->toBeTrue();
    expect($result['user']->phone)->toBe('+233244888000');
});

// ── users:purge-soft-deleted command ──────────────────────────────

it('anonymises soft-deleted users older than the recovery window', function (): void {
    $stale = User::factory()->client()->create();
    $stale->delete();
    User::withTrashed()->where('id', $stale->id)->update(['deleted_at' => now()->subDays(35)]); // past 30-day window

    $fresh = User::factory()->client()->create();
    $fresh->delete(); // just-deleted, well within window

    $active = User::factory()->client()->create();

    $this->artisan('users:purge-soft-deleted', ['--days' => 30])
        ->assertSuccessful();

    $anonymised = User::withTrashed()->find($stale->id);
    expect($anonymised->anonymized_at)->not->toBeNull() // tombstone kept, identity gone
        ->and($anonymised->phone)->toBeNull();
    expect(User::withTrashed()->find($fresh->id))->not->toBeNull(); // still in window
    expect(User::query()->find($active->id))->not->toBeNull(); // untouched
});

it('honours --dry-run by listing without deleting', function (): void {
    $stale = User::factory()->client()->create();
    $stale->delete();
    User::withTrashed()->where('id', $stale->id)->update(['deleted_at' => now()->subDays(40)]);

    $this->artisan('users:purge-soft-deleted', ['--days' => 30, '--dry-run' => true])
        ->expectsOutputToContain('would anonymise')
        ->assertSuccessful();

    expect(User::withTrashed()->find($stale->id))->not->toBeNull();
});

it('reports zero candidates when nothing is past the window', function (): void {
    $fresh = User::factory()->client()->create();
    $fresh->delete();

    $this->artisan('users:purge-soft-deleted', ['--days' => 30])
        ->expectsOutputToContain('No users older than 30 days')
        ->assertSuccessful();

    expect(User::withTrashed()->find($fresh->id))->not->toBeNull();
});
