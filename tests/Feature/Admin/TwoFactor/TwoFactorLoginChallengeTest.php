<?php

declare(strict_types=1);

use App\Filament\Pages\Auth\TwoFactorAwareLogin;
use App\Models\User;
use App\Services\Auth\TwoFactorService;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use PragmaRX\Google2FA\Google2FA as Google2FACore;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Role::firstOrCreate(['name' => 'super-admin', 'guard_name' => 'web']);

    $this->admin = User::factory()->create();
    $this->admin->assignRole('super-admin');

    Filament::setCurrentPanel(Filament::getPanel('admin'));
});

it('sends an email code instead of logging in when no second factor is set up', function (): void {
    // A password alone never opens the admin panel.
    Livewire\Livewire::test(TwoFactorAwareLogin::class)
        ->set('data.email', $this->admin->email)
        ->set('data.password', 'password')
        ->call('authenticate')
        ->assertHasNoErrors()
        ->assertSet('activeMethod', 'email');

    expect(Auth::guard('admin')->check())->toBeFalse();
});

it('rejects an invalid password without committing a session', function (): void {
    Livewire\Livewire::test(TwoFactorAwareLogin::class)
        ->set('data.email', $this->admin->email)
        ->set('data.password', 'wrong-password')
        ->call('authenticate')
        ->assertHasErrors(['data.email']);

    expect(Auth::guard('admin')->check())->toBeFalse();
});

it('issues the TOTP challenge when 2FA is enabled (does NOT log in yet)', function (): void {
    $service = app(TwoFactorService::class);
    $secret = $service->generateSecret();
    $service->enable($this->admin, $secret, $service->generateRecoveryCodes());
    Auth::guard('admin')->logout();

    $component = Livewire\Livewire::test(TwoFactorAwareLogin::class)
        ->set('data.email', $this->admin->email)
        ->set('data.password', 'password')
        ->call('authenticate')
        ->assertHasNoErrors();

    expect($component->get('challengedUserId'))->toBe($this->admin->id);
    expect(Auth::guard('admin')->check())->toBeFalse();
});

it('rebuilds the form schema in the same request after detecting 2FA (no stale email/password cache)', function (): void {
    // Regression: Filament caches the form schema for the duration of a
    // single request. Without clearing it after challenged state is set,
    // the admin sees email + password on the post-authenticate render
    // instead of the TOTP input - the next submit then feeds email+pwd
    // into completeTwoFactorChallenge and dies as "invalid TOTP".
    $service = app(TwoFactorService::class);
    $secret = $service->generateSecret();
    $service->enable($this->admin, $secret, $service->generateRecoveryCodes());
    Auth::guard('admin')->logout();

    $component = Livewire\Livewire::test(TwoFactorAwareLogin::class)
        ->set('data.email', $this->admin->email)
        ->set('data.password', 'password')
        ->call('authenticate');

    // Inspect the cached form schema directly: post-authenticate the form
    // must contain the TOTP input, not email/password.
    $instance = $component->instance();
    $componentNames = collect($instance->form->getComponents(true))
        ->map(fn ($c) => method_exists($c, 'getName') ? $c->getName() : null)
        ->filter()
        ->values()
        ->all();

    expect($componentNames)->toContain('verification_code');
    expect($componentNames)->not->toContain('email');
    expect($componentNames)->not->toContain('password');
});

it('completes login when a valid TOTP is submitted on the challenge step', function (): void {
    $service = app(TwoFactorService::class);
    $secret = $service->generateSecret();
    $service->enable($this->admin, $secret, $service->generateRecoveryCodes());
    Auth::guard('admin')->logout();

    $component = Livewire\Livewire::test(TwoFactorAwareLogin::class)
        ->set('data.email', $this->admin->email)
        ->set('data.password', 'password')
        ->call('authenticate');

    $code = (new Google2FACore)->getCurrentOtp($secret);
    $component
        ->set('data.verification_code', $code)
        ->call('authenticate')
        ->assertHasNoErrors();

    expect(Auth::guard('admin')->check())->toBeTrue();
    expect(Auth::guard('admin')->id())->toBe($this->admin->id);
});

it('rejects an invalid TOTP on the challenge step (no login)', function (): void {
    $service = app(TwoFactorService::class);
    $secret = $service->generateSecret();
    $service->enable($this->admin, $secret, $service->generateRecoveryCodes());
    Auth::guard('admin')->logout();

    $component = Livewire\Livewire::test(TwoFactorAwareLogin::class)
        ->set('data.email', $this->admin->email)
        ->set('data.password', 'password')
        ->call('authenticate');

    $component
        ->set('data.verification_code', '000000')
        ->call('authenticate')
        ->assertHasErrors(['data.verification_code']);

    expect(Auth::guard('admin')->check())->toBeFalse();
});

it('completes login with a valid recovery code and consumes it', function (): void {
    $service = app(TwoFactorService::class);
    $secret = $service->generateSecret();
    $codes = $service->generateRecoveryCodes();
    $service->enable($this->admin, $secret, $codes);
    Auth::guard('admin')->logout();

    $component = Livewire\Livewire::test(TwoFactorAwareLogin::class)
        ->set('data.email', $this->admin->email)
        ->set('data.password', 'password')
        ->call('authenticate');

    $component
        ->call('switchMethod', 'recovery')
        ->set('data.verification_code', $codes[0])
        ->call('authenticate')
        ->assertHasNoErrors();

    expect(Auth::guard('admin')->check())->toBeTrue();
    expect($this->admin->fresh()->two_factor_recovery_codes)->toHaveCount(7);
    expect($this->admin->fresh()->two_factor_recovery_codes)->not->toContain($codes[0]);
});

it('rejects re-using an already-consumed recovery code', function (): void {
    $service = app(TwoFactorService::class);
    $secret = $service->generateSecret();
    $codes = $service->generateRecoveryCodes();
    $service->enable($this->admin, $secret, $codes);

    $this->actingAs($this->admin);
    $service->consumeRecoveryCode($this->admin, $codes[0]);
    Auth::guard('admin')->logout();

    $component = Livewire\Livewire::test(TwoFactorAwareLogin::class)
        ->set('data.email', $this->admin->email)
        ->set('data.password', 'password')
        ->call('authenticate');

    $component
        ->call('switchMethod', 'recovery')
        ->set('data.verification_code', $codes[0])
        ->call('authenticate')
        ->assertHasErrors(['data.verification_code']);

    expect(Auth::guard('admin')->check())->toBeFalse();
});
