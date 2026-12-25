<?php

declare(strict_types=1);

use App\Enums\AdminVerificationMethod;
use App\Models\User;
use App\Services\Auth\AdminVerificationService;
use App\Services\Auth\TwoFactorService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redis;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->service = app(AdminVerificationService::class);
    $this->user = User::factory()->create([
        'email' => 'admin@example.test',
        'email_verified_at' => now(),
        'phone' => '+233244555111',
        'phone_verified_at' => now(),
    ]);
});

afterEach(function (): void {
    // Clear any leftover OTP keys in shared redis db so parallel runs don't bleed.
    Redis::del("admin_otp:email:{$this->user->id}");
    Redis::del("admin_otp:sms:{$this->user->id}");
});

// ── defaultMethodFor ──────────────────────────────────────────

it('returns null when no methods are enabled', function (): void {
    expect($this->service->defaultMethodFor($this->user))->toBeNull();
});

it('returns TOTP when only TOTP is enabled', function (): void {
    $svc = app(TwoFactorService::class);
    $svc->enable($this->user, $svc->generateSecret(), $svc->generateRecoveryCodes());

    expect($this->service->defaultMethodFor($this->user->fresh()))
        ->toBe(AdminVerificationMethod::Totp);
});

it('returns Email when only Email is enabled', function (): void {
    $this->user->forceFill(['admin_email_otp_enabled' => true])->save();

    expect($this->service->defaultMethodFor($this->user->fresh()))
        ->toBe(AdminVerificationMethod::Email);
});

it('returns SMS when only SMS is enabled', function (): void {
    $this->user->forceFill(['admin_sms_otp_enabled' => true])->save();

    expect($this->service->defaultMethodFor($this->user->fresh()))
        ->toBe(AdminVerificationMethod::Sms);
});

it('returns TOTP when all three are enabled (cascade priority)', function (): void {
    $svc = app(TwoFactorService::class);
    $svc->enable($this->user, $svc->generateSecret(), $svc->generateRecoveryCodes());
    $this->user->forceFill([
        'admin_email_otp_enabled' => true,
        'admin_sms_otp_enabled' => true,
    ])->save();

    expect($this->service->defaultMethodFor($this->user->fresh()))
        ->toBe(AdminVerificationMethod::Totp);
});

it('returns Email over SMS when both are on but not TOTP', function (): void {
    $this->user->forceFill([
        'admin_email_otp_enabled' => true,
        'admin_sms_otp_enabled' => true,
    ])->save();

    expect($this->service->defaultMethodFor($this->user->fresh()))
        ->toBe(AdminVerificationMethod::Email);
});

it('does NOT count Email OTP when the email is unverified', function (): void {
    $this->user->forceFill([
        'admin_email_otp_enabled' => true,
        'email_verified_at' => null,
    ])->save();

    expect($this->service->defaultMethodFor($this->user->fresh()))->toBeNull();
});

it('does NOT count SMS OTP when the phone is unverified', function (): void {
    $this->user->forceFill([
        'admin_sms_otp_enabled' => true,
        'phone_verified_at' => null,
    ])->save();

    expect($this->service->defaultMethodFor($this->user->fresh()))->toBeNull();
});

// ── sendCode + verifyCode (email) ─────────────────────────────

it('generates, stashes, and verifies an email OTP within the TTL', function (): void {
    $code = $this->service->sendCode($this->user, AdminVerificationMethod::Email);

    expect($code)->toMatch('/^\d{6}$/');

    // Redis stores the SHA-256 hash, not the plaintext.
    $stored = Redis::get("admin_otp:email:{$this->user->id}");
    expect($stored)->toBe(hash('sha256', $code));

    // Constant-time verify succeeds + clears the key.
    $ok = $this->service->verifyCode($this->user, AdminVerificationMethod::Email, $code);
    expect($ok)->toBeTrue();
    expect(Redis::get("admin_otp:email:{$this->user->id}"))->toBeNull();
});

it('rejects a wrong email OTP without clearing the stored code', function (): void {
    $code = $this->service->sendCode($this->user, AdminVerificationMethod::Email);

    expect($this->service->verifyCode($this->user, AdminVerificationMethod::Email, '000000'))
        ->toBeFalse();

    // Stored value still present so the user can retry with the right code.
    expect(Redis::get("admin_otp:email:{$this->user->id}"))->toBe(hash('sha256', $code));
});

it('refuses to verify a non-6-digit input even when stored', function (): void {
    $this->service->sendCode($this->user, AdminVerificationMethod::Email);

    expect($this->service->verifyCode($this->user, AdminVerificationMethod::Email, 'abcd12'))->toBeFalse();
    expect($this->service->verifyCode($this->user, AdminVerificationMethod::Email, '12345'))->toBeFalse();
});

// ── sendCode + verifyCode (sms) ───────────────────────────────

it('generates and verifies an SMS OTP', function (): void {
    $code = $this->service->sendCode($this->user, AdminVerificationMethod::Sms);

    expect($code)->toMatch('/^\d{6}$/');
    expect($this->service->verifyCode($this->user, AdminVerificationMethod::Sms, $code))->toBeTrue();
});

// ── TOTP guard ────────────────────────────────────────────────

it('returns false when verifyCode is called with TOTP (handled by TwoFactorService instead)', function (): void {
    expect($this->service->verifyCode($this->user, AdminVerificationMethod::Totp, '123456'))->toBeFalse();
});

it('logs the admin email code when running locally', function (): void {
    Log::spy();
    app()['env'] = 'local';

    try {
        $code = $this->service->sendCode($this->user, AdminVerificationMethod::Email);
    } finally {
        app()['env'] = 'testing';
    }

    Log::shouldHaveReceived('info')
        ->with("Local admin email code for admin@example.test: {$code}")
        ->once();
});

it('never logs the admin code outside local', function (): void {
    Log::spy();
    app()['env'] = 'production';

    try {
        $code = $this->service->sendCode($this->user, AdminVerificationMethod::Email);
    } finally {
        app()['env'] = 'testing';
    }

    Log::shouldNotHaveReceived('info', ["Local admin email code for admin@example.test: {$code}"]);
});
