<?php

declare(strict_types=1);

use App\Models\Country;
use App\Services\Sms\SmsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Redis;

/**
 * Pins the BE-H7 fix: a per-phone rate limiter sits in the
 * RequestOtp resolver BEFORE OtpService is called, so an attacker
 * rotating IPs (which trivially bypasses the GraphQL @throttle)
 * still can't burn more than 3 SMS per phone per hour. Same cap
 * is enforced in OtpService::isRateLimited as defence in depth.
 *
 * The per-IP @throttle on `requestOtp` is intentionally generous
 * (30/hr) - it's the backstop, not the binding constraint.
 */
uses(RefreshDatabase::class);

beforeEach(function () {
    config(['auth.otp.legacy_phone_login' => true]);
    Redis::connection()->flushdb();
    Cache::forget('active_countries');
    // Cache backend used by Laravel RateLimiter - wipe so tests
    // start clean (and don't bleed into each other).
    Cache::flush();

    Country::create([
        'name' => 'Ghana',
        'iso2' => 'GH',
        'iso3' => 'GHA',
        'phone_code' => '233',
        'is_active' => true,
        'phone_digits' => 10,
        'phone_starts_with_zero' => true,
    ]);

    // SMS happens for every successful requestOtp; mock to true so
    // the test exercises the rate limit path, not the SMS gateway.
    $sms = Mockery::mock(SmsService::class);
    $sms->shouldReceive('send')->andReturn(true)->byDefault();
    $this->app->instance(SmsService::class, $sms);
});

function fireRequestOtp(string $phone): \Illuminate\Testing\TestResponse
{
    \App\Models\User::query()->firstOrCreate(
        ['phone' => \App\Services\Auth\PhoneValidationService::normalize($phone)],
        ['email' => null, 'email_verified_at' => null],
    );

    return test()->postJson('/graphql', [
        'query' => '
            mutation ($phone: String!) {
                requestOtp(phone: $phone) {
                    success
                    message
                }
            }
        ',
        'variables' => ['phone' => $phone],
    ]);
}

it('allows 3 successful OTP requests per phone per hour', function () {
    $phone = '+233241234567';

    for ($i = 1; $i <= 3; $i++) {
        $r = fireRequestOtp($phone);
        $r->assertOk();
        expect($r->json('data.requestOtp.success'))->toBeTrue();
    }
});

it('rejects the 4th request for the same phone with a friendly Error', function () {
    $phone = '+233241234567';

    for ($i = 1; $i <= 3; $i++) {
        fireRequestOtp($phone)->assertOk();
    }

    $fourth = fireRequestOtp($phone);
    $fourth->assertOk();
    // GraphQL Error path - not a {success:false} payload.
    expect($fourth->json('errors.0.message'))
        ->toContain('Too many code requests for this number');
    expect($fourth->json('data.requestOtp'))->toBeNull();
});

it('isolates the rate limit per phone (different phones are not capped together)', function () {
    // Hit phone A three times, then phone B once. B should still
    // succeed - the limiter is keyed per normalized phone.
    $phoneA = '+233241234567';
    $phoneB = '+233557560032';

    for ($i = 1; $i <= 3; $i++) {
        fireRequestOtp($phoneA)->assertOk();
    }

    $r = fireRequestOtp($phoneB);
    $r->assertOk();
    expect($r->json('data.requestOtp.success'))->toBeTrue();
});

it('does not count failed SMS sends against the limiter', function () {
    // SMS gateway down → OtpService returns success:false. The
    // user shouldn't be penalised for that - they didn't get a
    // code, so they should be able to retry. The resolver-level
    // limiter (RateLimiter) only ticks on the success path.
    $sms = Mockery::mock(SmsService::class);
    $sms->shouldReceive('send')->andReturn(false);
    app()->instance(SmsService::class, $sms);

    $phone = '+233241234567';

    // Five SMS-failed attempts. Note: OtpService::isRateLimited
    // has its OWN per-phone counter that ticks BEFORE SMS - so
    // OtpService will start returning "Too many OTP requests..."
    // after 3 calls. That's the defence-in-depth check. What we
    // care about for THIS test: the resolver-level RateLimiter
    // entry stays at 0, never blocks a future retry.
    for ($i = 1; $i <= 5; $i++) {
        $r = fireRequestOtp($phone);
        $r->assertOk();
        expect($r->json('data.requestOtp.success'))->toBeFalse();
        // The resolver-level limiter throws an Error (different
        // shape from OtpService's success:false) - confirm we're
        // never hitting that path on SMS failure.
        expect($r->json('errors'))->toBeNull();
    }

    // The resolver-level limiter must not have ticked once.
    $key = 'otp:phone:+233241234567';
    expect(RateLimiter::attempts($key))->toBe(0);
    expect(RateLimiter::tooManyAttempts($key, 3))->toBeFalse();
});

it('normalizes the phone before keying the limiter', function () {
    // Local-format `0241234567` and international `+233241234567`
    // are the same number - both must hit the same rate-limit key.
    fireRequestOtp('0241234567')->assertOk();
    fireRequestOtp('+233241234567')->assertOk();
    fireRequestOtp('0241234567')->assertOk();

    // 4th call - should hit the limit no matter which format.
    $fourth = fireRequestOtp('+233241234567');
    expect($fourth->json('errors.0.message'))
        ->toContain('Too many code requests for this number');
});

it('per-IP @throttle is the backstop at 30/hr, not the binding constraint', function () {
    // Sanity check: hitting requestOtp 10 times on 10 different
    // phones from the same IP should NOT trip the @throttle (cap
    // is 30/hr). Each phone gets through cleanly because the
    // per-phone limiter is the binding constraint.
    //
    // Ghana phone format: +233 followed by 9 digits (the local
    // 0XXXXXXXXX with the leading 0 dropped). Using the 24X mobile
    // prefix range - fabricate 10 distinct valid numbers.
    for ($i = 0; $i < 10; $i++) {
        $phone = sprintf('+23324%07d', 1234567 + $i);
        $r = fireRequestOtp($phone);
        $r->assertOk();
        expect($r->json('data.requestOtp.success'))->toBeTrue();
    }
});

it('clears its limiter state when RateLimiter::clear() runs (admin path)', function () {
    // Pinning the recovery path: an admin who manually clears the
    // limiter cache (or it expires after PHONE_DECAY_SECONDS) lets
    // the user retry. Without this, a flaky-network user could be
    // locked out for the full hour.
    $phone = '+233241234567';

    for ($i = 1; $i <= 3; $i++) {
        fireRequestOtp($phone)->assertOk();
    }

    // Resolver-level limiter clear (mirrors what an admin support
    // tool would do).
    RateLimiter::clear('otp:phone:+233241234567');
    // OtpService limiter clear (the OtpService's defence-in-depth
    // counter is independent and lives in Redis with key prefix
    // `otp_rate:`).
    Redis::connection()->flushdb();

    $r = fireRequestOtp($phone);
    $r->assertOk();
    expect($r->json('data.requestOtp.success'))->toBeTrue();
});
