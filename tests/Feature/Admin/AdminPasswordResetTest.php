<?php

declare(strict_types=1);

use App\Models\AuditLog;
use App\Models\User;
use Filament\Facades\Filament;
use Filament\Notifications\Auth\ResetPassword;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Role::firstOrCreate(['name' => 'super-admin', 'guard_name' => 'web']);
    Role::firstOrCreate(['name' => 'support', 'guard_name' => 'web']);

    $this->admin = User::factory()->create([
        'email' => 'snad@nidlo.test',
        'password' => Hash::make('original-password'),
    ]);
    $this->admin->assignRole('super-admin');

    Filament::setCurrentPanel(Filament::getPanel('admin'));
});

it('renders the password-reset request form at /admin/password-reset/request', function (): void {
    $this->get('/admin/password-reset/request')
        ->assertSuccessful();
});

it('sends the reset link, dispatches notification, and audit-logs requested for an admin', function (): void {
    Notification::fake();

    Livewire\Livewire::test(\Filament\Pages\Auth\PasswordReset\RequestPasswordReset::class)
        ->set('data.email', $this->admin->email)
        ->call('request');

    Notification::assertSentTo($this->admin, ResetPassword::class);

    $log = AuditLog::query()->where('action', 'admin.password_reset_requested')->first();
    expect($log)->not->toBeNull();
    expect($log->subject_id)->toBe($this->admin->id);
    expect($log->metadata['email'])->toBe($this->admin->email);
});

it('does NOT audit-log a password reset request for a non-admin user', function (): void {
    Notification::fake();
    $client = User::factory()->client()->create(['email' => 'client@example.com']);

    Livewire\Livewire::test(\Filament\Pages\Auth\PasswordReset\RequestPasswordReset::class)
        ->set('data.email', $client->email)
        ->call('request');

    expect(AuditLog::query()->where('action', 'admin.password_reset_requested')->exists())->toBeFalse();
});

it('completes the reset, updates the password, and audit-logs completed', function (): void {
    $token = Password::broker()->createToken($this->admin);

    Livewire\Livewire::test(\Filament\Pages\Auth\PasswordReset\ResetPassword::class, [
        'email' => $this->admin->email,
        'token' => $token,
    ])
        ->set('password', 'new-strong-password')
        ->set('passwordConfirmation', 'new-strong-password')
        ->call('resetPassword')
        ->assertHasNoErrors();

    $fresh = $this->admin->fresh();
    expect(Hash::check('new-strong-password', $fresh->password))->toBeTrue();

    $log = AuditLog::query()->where('action', 'admin.password_reset_completed')->first();
    expect($log)->not->toBeNull();
    expect($log->subject_id)->toBe($this->admin->id);
});

it('rejects reset with an invalid token (no audit log, no password change)', function (): void {
    Livewire\Livewire::test(\Filament\Pages\Auth\PasswordReset\ResetPassword::class, [
        'email' => $this->admin->email,
        'token' => 'this-is-not-a-real-token',
    ])
        ->set('password', 'new-strong-password')
        ->set('passwordConfirmation', 'new-strong-password')
        ->call('resetPassword');

    $fresh = $this->admin->fresh();
    expect(Hash::check('original-password', $fresh->password))->toBeTrue();
    expect(AuditLog::query()->where('action', 'admin.password_reset_completed')->exists())->toBeFalse();
});
