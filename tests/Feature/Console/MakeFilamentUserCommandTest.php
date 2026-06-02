<?php

declare(strict_types=1);

use App\Models\AuditLog;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Permission::firstOrCreate(['name' => 'user.view', 'guard_name' => 'web']);
    Role::firstOrCreate(['name' => 'super-admin', 'guard_name' => 'web']);
    Role::firstOrCreate(['name' => 'support', 'guard_name' => 'web']);
    Role::firstOrCreate(['name' => 'finance', 'guard_name' => 'web']);
    Role::firstOrCreate(['name' => 'moderator', 'guard_name' => 'web']);

    Filament::setCurrentPanel(Filament::getPanel('admin'));
});

it('creates a user, assigns a role, and audit-logs the console invocation', function (): void {
    $this->artisan('make:filament-user', [
        '--name' => 'Ada Lovelace',
        '--email' => 'ada@nidlo.test',
        '--password' => 'secret-pw-12345',
    ])
        ->expectsQuestion('Assign which role?', 'support')
        ->assertSuccessful();

    $user = User::query()->where('email', 'ada@nidlo.test')->first();
    expect($user)->not->toBeNull();
    expect($user->first_name)->toBe('Ada');
    expect($user->last_name)->toBe('Lovelace');
    expect($user->hasRole('support'))->toBeTrue();

    $log = AuditLog::query()->where('action', 'admin_user.created_via_console')->first();
    expect($log)->not->toBeNull();
    expect($log->actor_id)->toBe($user->id);
    expect($log->metadata['email'])->toBe('ada@nidlo.test');
    expect($log->metadata['role'])->toBe('support');
    expect($log->metadata['via_console'])->toBeTrue();
    expect($log->user_agent)->toBe('artisan:make:filament-user');
});

it('splits a single-word name into first_name with empty last_name', function (): void {
    $this->artisan('make:filament-user', [
        '--name' => 'Mononym',
        '--email' => 'mono@nidlo.test',
        '--password' => 'secret-pw-12345',
    ])
        ->expectsQuestion('Assign which role?', 'finance')
        ->assertSuccessful();

    $user = User::query()->where('email', 'mono@nidlo.test')->first();
    expect($user->first_name)->toBe('Mononym');
    expect($user->last_name)->toBe('');
    expect($user->hasRole('finance'))->toBeTrue();
});
