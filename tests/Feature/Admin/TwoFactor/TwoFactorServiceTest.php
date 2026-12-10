<?php

declare(strict_types=1);

use App\Models\AuditLog;
use App\Models\User;
use App\Services\Auth\TwoFactorService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PragmaRX\Google2FA\Google2FA as Google2FACore;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->service = app(TwoFactorService::class);
    $this->user = User::factory()->create();
});

it('generates a non-empty secret', function (): void {
    $secret = $this->service->generateSecret();

    expect($secret)->toBeString();
    expect(strlen($secret))->toBeGreaterThan(15);
});

it('generates an inline QR (renderable as <img src> or raw SVG in a Blade view)', function (): void {
    // BaconQrCode (under Google2FAQRCode) picks its renderer at runtime based
    // on which PHP image extensions are loaded - local dev typically gets raw
    // SVG markup; CI with `gd` gets a base64 PNG data URL. Both are equally
    // valid for `<x-image>` / `<img src="...">` embedding, so assert structure
    // (a non-trivial blob that's one of the two shapes) rather than format.
    $secret = $this->service->generateSecret();
    $qr = $this->service->generateQrCode($this->user, $secret);

    expect($qr)->toBeString();
    expect(strlen($qr))->toBeGreaterThan(100);
    expect($qr)->toMatch('/<svg|data:image\/[a-z+]+;base64,/');
});

it('verifies a TOTP code computed from the same secret', function (): void {
    $secret = $this->service->generateSecret();

    // Use the upstream library to compute the current valid OTP, then assert
    // our service accepts it. This pins us to actual TOTP correctness rather
    // than trusting our own wrapper.
    $code = (new Google2FACore)->getCurrentOtp($secret);

    expect($this->service->verifyTotp($secret, $code))->toBeTrue();
});

it('rejects an invalid TOTP code', function (): void {
    $secret = $this->service->generateSecret();

    expect($this->service->verifyTotp($secret, '000000'))->toBeFalse();
    expect($this->service->verifyTotp($secret, 'abcdef'))->toBeFalse();
    expect($this->service->verifyTotp($secret, '12345'))->toBeFalse();
});

it('generates exactly 8 unique 10-hex recovery codes', function (): void {
    $codes = $this->service->generateRecoveryCodes();

    expect($codes)->toHaveCount(8);
    expect(array_unique($codes))->toHaveCount(8);

    foreach ($codes as $code) {
        expect($code)->toMatch('/^[0-9a-f]{10}$/');
    }
});

it('enables 2FA + persists encrypted secret + audit-logs user.2fa_enabled', function (): void {
    $secret = $this->service->generateSecret();
    $codes = $this->service->generateRecoveryCodes();

    $this->actingAs($this->user);
    $this->service->enable($this->user, $secret, $codes);

    $fresh = $this->user->fresh();
    expect($fresh->two_factor_secret)->toBe($secret);
    expect($fresh->two_factor_recovery_codes)->toBe($codes);
    expect($fresh->two_factor_confirmed_at)->not->toBeNull();
    expect($fresh->hasTwoFactorEnabled())->toBeTrue();

    expect(AuditLog::query()->where('action', 'user.2fa_enabled')->where('subject_id', $this->user->id)->exists())->toBeTrue();
});

it('disables 2FA + wipes all 3 fields + audit-logs user.2fa_disabled', function (): void {
    $secret = $this->service->generateSecret();
    $codes = $this->service->generateRecoveryCodes();
    $this->actingAs($this->user);
    $this->service->enable($this->user, $secret, $codes);

    $this->service->disable($this->user->fresh());

    $fresh = $this->user->fresh();
    expect($fresh->two_factor_secret)->toBeNull();
    expect($fresh->two_factor_recovery_codes)->toBeNull();
    expect($fresh->two_factor_confirmed_at)->toBeNull();
    expect($fresh->hasTwoFactorEnabled())->toBeFalse();

    expect(AuditLog::query()->where('action', 'user.2fa_disabled')->where('subject_id', $this->user->id)->exists())->toBeTrue();
});

it('consumeRecoveryCode removes a valid code on success and is idempotent on second consumption', function (): void {
    $secret = $this->service->generateSecret();
    $codes = $this->service->generateRecoveryCodes();
    $this->actingAs($this->user);
    $this->service->enable($this->user, $secret, $codes);

    $codeToConsume = $codes[0];

    expect($this->service->consumeRecoveryCode($this->user->fresh(), $codeToConsume))->toBeTrue();
    expect($this->user->fresh()->two_factor_recovery_codes)->toHaveCount(7);
    expect($this->user->fresh()->two_factor_recovery_codes)->not->toContain($codeToConsume);

    // Second consumption of the same code returns false (already removed).
    expect($this->service->consumeRecoveryCode($this->user->fresh(), $codeToConsume))->toBeFalse();
    expect($this->user->fresh()->two_factor_recovery_codes)->toHaveCount(7);

    // The audit log should have ONE entry for the consumed code, not two.
    $consumedLogs = AuditLog::query()
        ->where('action', 'user.2fa_recovery_consumed')
        ->where('subject_id', $this->user->id)
        ->count();
    expect($consumedLogs)->toBe(1);
});

it('consumeRecoveryCode returns false for a code never issued to the user', function (): void {
    $secret = $this->service->generateSecret();
    $codes = $this->service->generateRecoveryCodes();
    $this->actingAs($this->user);
    $this->service->enable($this->user, $secret, $codes);

    expect($this->service->consumeRecoveryCode($this->user->fresh(), 'deadbeef99'))->toBeFalse();
});

it('encrypts the recovery_codes column at rest (database is not plaintext JSON)', function (): void {
    $secret = $this->service->generateSecret();
    $codes = $this->service->generateRecoveryCodes();
    $this->actingAs($this->user);
    $this->service->enable($this->user, $secret, $codes);

    // Read the raw column value bypassing the cast to assert it's encrypted.
    $raw = \DB::table('users')->where('id', $this->user->id)->value('two_factor_recovery_codes');

    expect($raw)->toBeString();
    foreach ($codes as $code) {
        expect($raw)->not->toContain($code);
    }
});
