<?php

declare(strict_types=1);

use App\Models\Country;
use App\Services\Sms\SmsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Redis;

/**
 * BE-NIDLO-AUTH-RL-01 - CGNAT-safe auth rate limiting.
 *
 * Ghana's carriers (MTN / Telecel / AT) run carrier-grade NAT: thousands
 * of subscribers egress through a tiny pool of public IPs. The bug we're
 * fixing: an IP-keyed @throttle made one user trip the limit and lock
 * out everyone else on that NAT pool ("different phone, same IP, still
 * restricted"). These tests pin that the tight gate is now phone /
 * identity and the IP limit is only a loose anti-spray backstop.
 */
uses(RefreshDatabase::class);

beforeEach(function () {
    config(['auth.otp.legacy_phone_login' => true]);
    Redis::connection()->flushdb();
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

    $sms = Mockery::mock(SmsService::class);
    $sms->shouldReceive('send')->andReturn(true)->byDefault();
    $this->app->instance(SmsService::class, $sms);
});

/** POST a requestOtp from a specific (simulated CGNAT) client IP. */
function requestOtpFromIp(string $phone, string $ip): \Illuminate\Testing\TestResponse
{
    \App\Models\User::query()->firstOrCreate(
        ['phone' => \App\Services\Auth\PhoneValidationService::normalize($phone)],
        ['email' => null, 'email_verified_at' => null],
    );

    return test()->call(
        'POST',
        '/graphql',
        [],
        [],
        [],
        ['REMOTE_ADDR' => $ip, 'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'],
        json_encode([
            'query' => 'mutation ($phone: String!) { requestOtp(phone: $phone) { success message } }',
            'variables' => ['phone' => $phone],
        ]),
    );
}

/** Resolve a registered named limiter closure with a faked GraphQL request. */
function resolveLimiter(string $name, array $variables, string $ip = '10.0.0.1'): array
{
    $request = Request::create(
        '/graphql',
        'POST',
        ['variables' => $variables],
        [],
        [],
        ['REMOTE_ADDR' => $ip],
    );

    $limiter = RateLimiter::limiter($name);
    $result = $limiter($request);

    return is_array($result) ? $result : [$result];
}

it('does NOT block a second phone on the SAME NAT IP (the CGNAT bug)', function () {
    $natIp = '41.66.220.10'; // one MTN CGNAT egress IP, shared by many
    $phoneA = '+233241234567';
    $phoneB = '+233557560032';

    // Phone A burns its per-phone cap (resolver gate = 3/hr).
    for ($i = 1; $i <= 3; $i++) {
        requestOtpFromIp($phoneA, $natIp)->assertOk();
    }
    $aCapped = requestOtpFromIp($phoneA, $natIp);
    expect($aCapped->json('errors.0.message'))
        ->toContain('Too many code requests for this number');

    // Phone B - DIFFERENT subscriber, SAME NAT IP - must still work.
    // Pre-fix this 403'd because the IP bucket was already spent.
    $bFirst = requestOtpFromIp($phoneB, $natIp);
    $bFirst->assertOk();
    expect($bFirst->json('data.requestOtp.success'))->toBeTrue()
        ->and($bFirst->json('errors'))->toBeNull();
});

it('still caps a single phone regardless of IP rotation', function () {
    $phone = '+233241234567';

    // Attacker rotates IPs to dodge IP throttle - the per-phone gate
    // still binds at 3/hr.
    requestOtpFromIp($phone, '1.1.1.1')->assertOk();
    requestOtpFromIp($phone, '2.2.2.2')->assertOk();
    requestOtpFromIp($phone, '3.3.3.3')->assertOk();

    $fourth = requestOtpFromIp($phone, '4.4.4.4');
    expect($fourth->json('errors.0.message'))
        ->toContain('Too many code requests for this number')
        ->and($fourth->json('data.requestOtp'))->toBeNull();
});

it('lets many distinct phones through one NAT IP at realistic volume', function () {
    // 15 different subscribers on one MTN NAT pool each request one OTP.
    // Pre-fix the old 30/IP/hr backstop would start biting around the
    // 30th; the per-phone gate (1 each) never trips. All must succeed.
    $natIp = '41.66.220.20';
    for ($i = 0; $i < 15; $i++) {
        $phone = sprintf('+23324%07d', 1000000 + $i);
        $r = requestOtpFromIp($phone, $natIp);
        $r->assertOk();
        expect($r->json('data.requestOtp.success'))->toBeTrue();
    }
});

it('otp-request limiter keys tight by phone and loose by IP', function () {
    $limits = resolveLimiter('otp-request', ['phone' => '0241234567'], '9.9.9.9');
    $keys = array_map(fn ($l) => $l->key, $limits);

    // Normalised phone bucket present (0241... -> +233241...)
    expect($keys)->toContain('otp-req:phone:+233241234567')
        ->and($keys)->toContain('otp-req:ip:9.9.9.9');

    // The per-phone limit is the TIGHT one (5/hr), IP is the LOOSE
    // backstop (100/hr) - IP must never be the binding constraint.
    $byKey = collect($limits)->keyBy('key');
    expect($byKey['otp-req:phone:+233241234567']->maxAttempts)->toBe(5)
        ->and($byKey['otp-req:ip:9.9.9.9']->maxAttempts)->toBe(100);
});

it('otp-request falls back to IP-only when no phone variable is present', function () {
    $limits = resolveLimiter('otp-request', [], '8.8.8.8');
    $keys = array_map(fn ($l) => $l->key, $limits);

    expect($keys)->toBe(['otp-req:ip:8.8.8.8']);
});

it('otp-verify limiter keys by phone with a loose IP backstop', function () {
    $limits = resolveLimiter('otp-verify', ['phone' => '+233557560032'], '7.7.7.7');
    $byKey = collect($limits)->keyBy('key');

    expect($byKey)->toHaveKeys([
        'otp-vfy:phone:+233557560032',
        'otp-vfy:ip:7.7.7.7',
    ]);
    // Generous per-phone (real gate is OtpService's failed-attempt
    // lockout); IP is a high anti-brute-force-spray ceiling.
    expect($byKey['otp-vfy:phone:+233557560032']->maxAttempts)->toBe(20)
        ->and($byKey['otp-vfy:ip:7.7.7.7']->maxAttempts)->toBe(150);
});

it('social-login limiter keys by hash(provider+token), not IP', function () {
    $limits = resolveLimiter('social-login', [
        'provider' => 'google',
        'token' => 'id-token-abc',
    ], '6.6.6.6');
    $keys = array_map(fn ($l) => $l->key, $limits);

    $expectedHash = 'social:tok:'.hash('sha256', 'google|id-token-abc');
    expect($keys)->toContain($expectedHash)
        ->and($keys)->toContain('social:ip:6.6.6.6');

    // Two different subscribers behind one NAT IP have different tokens
    // -> different buckets -> they never collide.
    $other = resolveLimiter('social-login', [
        'provider' => 'google',
        'token' => 'id-token-xyz',
    ], '6.6.6.6');
    $otherHash = 'social:tok:'.hash('sha256', 'google|id-token-xyz');
    expect(array_map(fn ($l) => $l->key, $other))->toContain($otherHash)
        ->and($otherHash)->not->toBe($expectedHash);
});

it('account-restore limiter keys by session id with a loose IP backstop', function () {
    $request = Request::create('/graphql', 'POST', [], [], [], ['REMOTE_ADDR' => '5.5.5.5']);
    $request->setLaravelSession(app('session')->driver());
    $sessionId = $request->session()->getId();

    $limiter = RateLimiter::limiter('account-restore');
    $limits = $limiter($request);
    $keys = array_map(fn ($l) => $l->key, $limits);

    expect($keys)->toContain('restore:sess:'.$sessionId)
        ->and($keys)->toContain('restore:ip:5.5.5.5');
});
