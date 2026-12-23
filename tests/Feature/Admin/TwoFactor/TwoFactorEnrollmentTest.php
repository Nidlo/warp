<?php

declare(strict_types=1);

use App\Filament\Pages\Auth\EnableTwoFactor;
use App\Models\User;
use App\Services\Auth\TwoFactorService;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PragmaRX\Google2FA\Google2FA as Google2FACore;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Role::firstOrCreate(['name' => 'super-admin', 'guard_name' => 'web']);

    $this->admin = User::factory()->create();
    $this->admin->assignRole('super-admin');

    Filament::setCurrentPanel(Filament::getPanel('admin'));
});

it('renders the enrollment form with a fresh QR + secret for an unenrolled admin', function (): void {
    $this->actingAs($this->admin);

    $component = Livewire\Livewire::test(EnableTwoFactor::class);

    $secret = $component->get('pendingSecret');
    $qr = $component->get('pendingQrCode');

    expect($secret)->toBeString();
    expect(strlen($secret))->toBeGreaterThan(15);
    // QR shape is renderer-dependent (SVG markup vs PNG data URL); see
    // TwoFactorServiceTest for the explanation.
    expect($qr)->toMatch('/<svg|data:image\/[a-z+]+;base64,/');
});

it('verifies a valid TOTP and enables 2FA with 8 fresh recovery codes', function (): void {
    $this->actingAs($this->admin);

    $component = Livewire\Livewire::test(EnableTwoFactor::class);
    $secret = $component->get('pendingSecret');
    $code = (new Google2FACore)->getCurrentOtp($secret);

    $component
        ->set('data.verification_code', $code)
        ->call('verifyAndEnable')
        ->assertHasNoErrors();

    $fresh = $this->admin->fresh();
    expect($fresh->hasTwoFactorEnabled())->toBeTrue();
    expect($fresh->two_factor_recovery_codes)->toHaveCount(8);

    // Recovery codes are exposed ONCE on the component after enrollment.
    $shown = $component->get('freshRecoveryCodes');
    expect($shown)->toHaveCount(8);
});

it('rejects an invalid TOTP and does not enable 2FA', function (): void {
    $this->actingAs($this->admin);

    Livewire\Livewire::test(EnableTwoFactor::class)
        ->set('data.verification_code', '000000')
        ->call('verifyAndEnable')
        ->assertHasErrors(['data.verification_code']);

    expect($this->admin->fresh()->hasTwoFactorEnabled())->toBeFalse();
});

it('shows the disable button (and not enrollment form) when 2FA is already enabled', function (): void {
    $service = app(TwoFactorService::class);
    $this->actingAs($this->admin);
    $service->enable($this->admin, $service->generateSecret(), $service->generateRecoveryCodes());

    $component = Livewire\Livewire::test(EnableTwoFactor::class);

    // Already enrolled → no fresh secret/QR rendered for re-enrollment.
    expect($component->get('pendingSecret'))->toBeNull();
    expect($component->get('pendingQrCode'))->toBeNull();
});

it('disables 2FA and wipes the secret + recovery codes', function (): void {
    $service = app(TwoFactorService::class);
    $this->actingAs($this->admin);
    $service->enable($this->admin, $service->generateSecret(), $service->generateRecoveryCodes());

    Livewire\Livewire::test(EnableTwoFactor::class)
        ->call('disableTwoFactor');

    $fresh = $this->admin->fresh();
    expect($fresh->two_factor_secret)->toBeNull();
    expect($fresh->two_factor_recovery_codes)->toBeNull();
    expect($fresh->two_factor_confirmed_at)->toBeNull();
});

it('renders the second-factor banner as a warning surface with a set-up button', function (): void {
    $this->actingAs($this->admin);

    $html = view('filament.partials.second-factor-banner')->render();

    expect($html)
        ->toContain('data-testid="second-factor-suggestion-banner"')
        ->toContain('Your admin account has no second factor.')
        ->toContain('Set up second factor')
        ->toContain(EnableTwoFactor::getUrl())
        ->toContain('fi-color-warning')
        ->not->toContain('amber');
});
