<?php

declare(strict_types=1);

use App\Models\AuditLog;
use App\Models\User;
use Database\Seeders\InitialSuperAdminSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

it('creates a super-admin user via the seeder when none exists', function (): void {
    Role::firstOrCreate(['name' => 'super-admin', 'guard_name' => 'web']);

    config()->set('admin.bootstrap.email', 'bootstrap@nidlo.test');
    config()->set('admin.bootstrap.password', 'test-bootstrap-pw');

    $this->seed(InitialSuperAdminSeeder::class);

    $user = User::query()->where('email', 'bootstrap@nidlo.test')->first();
    expect($user)->not->toBeNull();
    expect($user->first_name)->toBe('Snad');
    expect($user->hasRole('super-admin'))->toBeTrue();

    $log = AuditLog::query()->where('action', 'admin_user.seeded_initial')->first();
    expect($log)->not->toBeNull();
    expect($log->actor_id)->toBe($user->id);
    expect($log->metadata['email'])->toBe('bootstrap@nidlo.test');
    expect($log->metadata['role'])->toBe('super-admin');
    expect($log->metadata['via_seeder'])->toBeTrue();
});

it('is idempotent: a second run does not duplicate the super-admin', function (): void {
    Role::firstOrCreate(['name' => 'super-admin', 'guard_name' => 'web']);

    config()->set('admin.bootstrap.email', 'idempotent@nidlo.test');
    config()->set('admin.bootstrap.password', 'test-bootstrap-pw');

    $this->seed(InitialSuperAdminSeeder::class);
    $this->seed(InitialSuperAdminSeeder::class);

    $count = User::query()
        ->whereHas('roles', fn ($q) => $q->where('name', 'super-admin'))
        ->count();

    expect($count)->toBe(1);

    // Only the FIRST run writes the create-event audit log. Subsequent
    // no-ops don't audit (nothing changed). Updates that DO change state
    // would write a separate admin_user.bootstrap_updated entry.
    $logCount = AuditLog::query()->where('action', 'admin_user.seeded_initial')->count();
    expect($logCount)->toBe(1);
});

it('is a no-op when the super-admin role does not yet exist', function (): void {
    // Note: no AdminRoleSeeder run, no Role created.
    config()->set('admin.bootstrap.email', 'norole@nidlo.test');
    config()->set('admin.bootstrap.password', 'irrelevant');

    $this->seed(InitialSuperAdminSeeder::class);

    expect(User::query()->where('email', 'norole@nidlo.test')->exists())->toBeFalse();
    expect(AuditLog::query()->where('action', 'admin_user.seeded_initial')->exists())->toBeFalse();
});
