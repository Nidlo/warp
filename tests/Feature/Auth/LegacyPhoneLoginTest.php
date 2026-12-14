<?php

declare(strict_types=1);

use App\Models\Country;
use App\Models\User;
use App\Services\Auth\EmailOtpSender;
use App\Services\Sms\SmsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Redis;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    foreach (['otp', 'otp_rate', 'otp_failed', 'otp_lockout'] as $prefix) {
        Redis::del("{$prefix}:phone:+233241234567", "{$prefix}:email:ama@example.com");
    }
    Cache::forget('active_countries');
    Country::create([
        'name' => 'Ghana', 'iso2' => 'GH', 'iso3' => 'GHA', 'phone_code' => '233',
        'is_active' => true, 'phone_digits' => 10, 'phone_starts_with_zero' => true,
    ]);

    $this->sms = Mockery::mock(SmsService::class);
    $this->app->instance(SmsService::class, $this->sms);
});

function requestPhoneCode(): Illuminate\Testing\TestResponse
{
    return test()->postJson('/graphql', [
        'query' => 'mutation { requestOtp(phone: "+233241234567") { success message } }',
    ]);
}

function verifyPhoneCode(string $code): Illuminate\Testing\TestResponse
{
    return test()->postJson('/graphql', [
        'query' => 'mutation ($c: String!) { verifyOtp(phone: "+233241234567", code: $c) { requiresEmail user { id } } }',
        'variables' => ['c' => $code],
    ]);
}

it('ends phone sign-in when the legacy flag is off', function () {
    config(['auth.otp.legacy_phone_login' => false]);
    User::factory()->phoneOnly()->create(['phone' => '+233241234567']);
    $this->sms->shouldNotReceive('send');

    expect(requestPhoneCode()->json('errors.0.message'))
        ->toBe('Phone sign-in has ended. Continue with email, Google or Apple.');

    Redis::setex('otp:phone:+233241234567', 300, hash('sha256', '123456'));
    expect(verifyPhoneCode('123456')->json('errors.0.message'))
        ->toBe('Phone sign-in has ended. Continue with email, Google or Apple.');
    expect(auth('web')->check())->toBeFalse();
});

it('sends accounts with a verified email to email sign-in', function () {
    config(['auth.otp.legacy_phone_login' => true]);
    User::factory()->create(['phone' => '+233241234567']);
    $this->sms->shouldNotReceive('send');

    expect(requestPhoneCode()->json('errors.0.message'))->toBe('Sign in with your email instead.');

    Redis::setex('otp:phone:+233241234567', 300, hash('sha256', '123456'));
    expect(verifyPhoneCode('123456')->json('errors.0.message'))->toBe('Sign in with your email instead.');
    expect(auth('web')->check())->toBeFalse();
});

it('answers an unknown number like a known one without sending or creating anything', function () {
    config(['auth.otp.legacy_phone_login' => true]);
    $this->sms->shouldNotReceive('send');

    requestPhoneCode()
        ->assertJsonPath('data.requestOtp.success', true)
        ->assertJsonPath('data.requestOtp.message', 'Verification code sent.');

    expect(Redis::get('otp:phone:+233241234567'))->toBeNull()
        ->and(User::withTrashed()->where('phone', '+233241234567')->exists())->toBeFalse();
});

it('never creates an account from a phone code', function () {
    config(['auth.otp.legacy_phone_login' => true]);
    Redis::setex('otp:phone:+233241234567', 300, hash('sha256', '123456'));

    expect(verifyPhoneCode('123456')->json('errors.0.message'))->toBe('Sign in with your email instead.')
        ->and(User::query()->count())->toBe(0);
});

it('stops offering phone sign-in once the account adds an email', function () {
    config(['auth.otp.legacy_phone_login' => true]);
    $user = User::factory()->phoneOnly()->create(['phone' => '+233241234567']);
    $this->sms->shouldReceive('send')->once()->andReturnTrue();

    requestPhoneCode()->assertJsonPath('data.requestOtp.success', true);

    $user->update(['email' => 'ama@example.com', 'email_verified_at' => now()]);

    expect(requestPhoneCode()->json('errors.0.message'))->toBe('Sign in with your email instead.');
});

it('tells the sign-in page whether to offer phone sign-in', function (bool $flag) {
    config(['auth.otp.legacy_phone_login' => $flag]);

    $this->postJson('/graphql', ['query' => '{ authOptions { legacyPhoneLogin } }'])
        ->assertJsonPath('data.authOptions.legacyPhoneLogin', $flag);
})->with([true, false]);

it('does not ask email sign-ins for an email', function () {
    $sender = Mockery::mock(EmailOtpSender::class);
    $sender->shouldReceive('send')->andReturnTrue();
    $this->app->instance(EmailOtpSender::class, $sender);
    Redis::setex('otp:email:ama@example.com', 600, hash('sha256', '123456'));

    $this->postJson('/graphql', [
        'query' => 'mutation { verifyEmailOtp(email: "ama@example.com", code: "123456") { requiresEmail } }',
    ])->assertJsonPath('data.verifyEmailOtp.requiresEmail', false);
});
