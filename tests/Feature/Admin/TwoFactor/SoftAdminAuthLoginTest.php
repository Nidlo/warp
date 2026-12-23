<?php

declare(strict_types=1);

use App\Enums\AdminVerificationMethod;
use App\Filament\Pages\Auth\TwoFactorAwareLogin;
use App\Models\User;
use App\Services\Auth\AdminVerificationService;
use App\Services\Auth\TwoFactorService;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Redis;
use PragmaRX\Google2FA\Google2FA as Google2FACore;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Role::firstOrCreate(['name' => 'super-admin', 'guard_name' => 'web']);

    $this->admin = User::factory()->create([
        'email' => 'softadmin@example.test',
        'email_verified_at' => now(),
        'phone' => '+233244000222',
        'phone_verified_at' => now(),
    ]);
    $this->admin->assignRole('super-admin');

    Filament::setCurrentPanel(Filament::getPanel('admin'));
});

afterEach(function (): void {
    Redis::del("admin_otp:email:{$this->admin->id}");
    Redis::del("admin_otp:sms:{$this->admin->id}");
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

it('prompts for TOTP when TOTP is enabled and the user logs in', function (): void {
    $svc = app(TwoFactorService::class);
    $secret = $svc->generateSecret();
    $svc->enable($this->admin, $secret, $svc->generateRecoveryCodes());
    Auth::guard('admin')->logout();

    $component = Livewire\Livewire::test(TwoFactorAwareLogin::class)
        ->set('data.email', $this->admin->email)
        ->set('data.password', 'password')
        ->call('authenticate')
        ->assertHasNoErrors();

    expect($component->get('challengedUserId'))->toBe($this->admin->id);
    expect($component->get('activeMethod'))->toBe('totp');
    expect(Auth::guard('admin')->check())->toBeFalse();

    $code = (new Google2FACore)->getCurrentOtp($secret);
    $component
        ->set('data.verification_code', $code)
        ->call('authenticate')
        ->assertHasNoErrors();

    expect(Auth::guard('admin')->check())->toBeTrue();
});

it('prompts for Email OTP when only Email is enabled and verifies it', function (): void {
    $this->admin->forceFill(['admin_email_otp_enabled' => true])->save();

    $component = Livewire\Livewire::test(TwoFactorAwareLogin::class)
        ->set('data.email', $this->admin->email)
        ->set('data.password', 'password')
        ->call('authenticate');

    expect($component->get('activeMethod'))->toBe('email');
    expect(Auth::guard('admin')->check())->toBeFalse();

    // sendCode wrote a hash to redis - pull the user-side plaintext by
    // calling the service ourselves so we know what to type in.
    Redis::del("admin_otp:email:{$this->admin->id}");
    $svc = app(AdminVerificationService::class);
    $code = $svc->sendCode($this->admin->fresh(), AdminVerificationMethod::Email);

    $component
        ->set('data.verification_code', $code)
        ->call('authenticate')
        ->assertHasNoErrors();

    expect(Auth::guard('admin')->check())->toBeTrue();
    expect(Auth::guard('admin')->id())->toBe($this->admin->id);
});

it('prompts for SMS OTP when only SMS is enabled and verifies it', function (): void {
    $this->admin->forceFill(['admin_sms_otp_enabled' => true])->save();

    $component = Livewire\Livewire::test(TwoFactorAwareLogin::class)
        ->set('data.email', $this->admin->email)
        ->set('data.password', 'password')
        ->call('authenticate');

    expect($component->get('activeMethod'))->toBe('sms');

    Redis::del("admin_otp:sms:{$this->admin->id}");
    $code = app(AdminVerificationService::class)->sendCode(
        $this->admin->fresh(),
        AdminVerificationMethod::Sms,
    );

    $component
        ->set('data.verification_code', $code)
        ->call('authenticate')
        ->assertHasNoErrors();

    expect(Auth::guard('admin')->check())->toBeTrue();
});

it('switches from TOTP to Email when the admin clicks the fallback', function (): void {
    $svc = app(TwoFactorService::class);
    $svc->enable($this->admin, $svc->generateSecret(), $svc->generateRecoveryCodes());
    $this->admin->forceFill(['admin_email_otp_enabled' => true])->save();
    Auth::guard('admin')->logout();

    $component = Livewire\Livewire::test(TwoFactorAwareLogin::class)
        ->set('data.email', $this->admin->email)
        ->set('data.password', 'password')
        ->call('authenticate');

    expect($component->get('activeMethod'))->toBe('totp'); // priority wins

    // Admin lost their phone - switch to email instead.
    $component->call('switchMethod', 'email');
    expect($component->get('activeMethod'))->toBe('email');

    // Verify with the email code that was sent on switch.
    Redis::del("admin_otp:email:{$this->admin->id}");
    $code = app(AdminVerificationService::class)->sendCode(
        $this->admin->fresh(),
        AdminVerificationMethod::Email,
    );
    $component
        ->set('data.verification_code', $code)
        ->call('authenticate')
        ->assertHasNoErrors();

    expect(Auth::guard('admin')->check())->toBeTrue();
});

it('refuses switchMethod to a method the user has not enabled (no escalation)', function (): void {
    $svc = app(TwoFactorService::class);
    $svc->enable($this->admin, $svc->generateSecret(), $svc->generateRecoveryCodes());
    // Note: Email + SMS NOT enabled.
    Auth::guard('admin')->logout();

    $component = Livewire\Livewire::test(TwoFactorAwareLogin::class)
        ->set('data.email', $this->admin->email)
        ->set('data.password', 'password')
        ->call('authenticate');

    expect($component->get('activeMethod'))->toBe('totp');

    // Try to switch to email - should be a no-op (admin hasn't enabled it).
    $component->call('switchMethod', 'email');
    expect($component->get('activeMethod'))->toBe('totp'); // unchanged
});

it('allows the recovery-code fallback when TOTP is enabled', function (): void {
    $svc = app(TwoFactorService::class);
    $secret = $svc->generateSecret();
    $codes = $svc->generateRecoveryCodes();
    $svc->enable($this->admin, $secret, $codes);
    Auth::guard('admin')->logout();

    $component = Livewire\Livewire::test(TwoFactorAwareLogin::class)
        ->set('data.email', $this->admin->email)
        ->set('data.password', 'password')
        ->call('authenticate');

    $component->call('switchMethod', 'recovery');
    expect($component->get('activeMethod'))->toBe('recovery');

    $component
        ->set('data.verification_code', $codes[0])
        ->call('authenticate')
        ->assertHasNoErrors();

    expect(Auth::guard('admin')->check())->toBeTrue();
});

it('rejects an invalid email OTP without committing the login', function (): void {
    $this->admin->forceFill(['admin_email_otp_enabled' => true])->save();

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

it('still rejects a wrong password before any second-factor branching', function (): void {
    Livewire\Livewire::test(TwoFactorAwareLogin::class)
        ->set('data.email', $this->admin->email)
        ->set('data.password', 'wrong-password')
        ->call('authenticate')
        ->assertHasErrors(['data.email']);

    expect(Auth::guard('admin')->check())->toBeFalse();
});
