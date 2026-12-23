<?php

declare(strict_types=1);

use App\Services\Auth\OtpService;
use App\Services\Sms\SmsService;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redis;

beforeEach(function () {
    // Flush all keys in the Redis database to isolate tests
    Redis::connection()->flushdb();
});

it('sends an OTP and stores it in Redis', function () {
    $smsService = Mockery::mock(SmsService::class);
    $smsService->shouldReceive('send')
        ->once()
        ->withArgs(fn (string $phone, string $message) => str_contains($message, 'verification code'))
        ->andReturn(true);

    $otpService = new OtpService($smsService, Mockery::mock(\App\Services\Auth\EmailOtpSender::class));
    $result = $otpService->requestOtp('+233241234567');

    expect($result['success'])->toBeTrue();
    expect($result['message'])->toBe('Verification code sent.');
    expect(Redis::get('otp:phone:+233241234567'))->not()->toBeNull();
});

it('normalizes Ghana phone numbers', function () {
    $smsService = Mockery::mock(SmsService::class);
    $smsService->shouldReceive('send')
        ->once()
        ->andReturn(true);

    $otpService = new OtpService($smsService, Mockery::mock(\App\Services\Auth\EmailOtpSender::class));

    // Local format (0241234567) should normalize to +233241234567
    $result = $otpService->requestOtp('0241234567');

    expect($result['success'])->toBeTrue();
    expect(Redis::get('otp:phone:+233241234567'))->not()->toBeNull();
});

it('verifies a valid OTP', function () {
    $capturedCode = null;

    $smsService = Mockery::mock(SmsService::class);
    $smsService->shouldReceive('send')
        ->once()
        ->withArgs(function (string $phone, string $message) use (&$capturedCode) {
            preg_match('/code is: (\d{6})/', $message, $m);
            $capturedCode = $m[1] ?? null;

            return true;
        })
        ->andReturn(true);

    $otpService = new OtpService($smsService, Mockery::mock(\App\Services\Auth\EmailOtpSender::class));
    $otpService->requestOtp('+233241234567');

    $result = $otpService->verifyOtp('+233241234567', (string) $capturedCode);

    expect($result['success'])->toBeTrue();
    expect($result['message'])->toBe('Phone verified successfully.');
    expect(Redis::get('otp:phone:+233241234567'))->toBeNull();
});

it('rejects an invalid OTP code', function () {
    $smsService = Mockery::mock(SmsService::class);
    $smsService->shouldReceive('send')->once()->andReturn(true);

    $otpService = new OtpService($smsService, Mockery::mock(\App\Services\Auth\EmailOtpSender::class));
    $otpService->requestOtp('+233241111111');

    $result = $otpService->verifyOtp('+233241111111', '000000');

    expect($result['success'])->toBeFalse();
    expect($result['message'])->toContain('Invalid code');
});

it('rejects expired OTP', function () {
    $smsService = Mockery::mock(SmsService::class);

    $otpService = new OtpService($smsService, Mockery::mock(\App\Services\Auth\EmailOtpSender::class));

    // No OTP stored - simulates expiration
    $result = $otpService->verifyOtp('+233242222222', '123456');

    expect($result['success'])->toBeFalse();
    expect($result['message'])->toContain('expired');
});

it('accepts the correct code after a single wrong attempt within TTL', function () {
    // SMS OTPs are paid (Arkesel). A single mistype must NOT burn the code -
    // the user should be able to enter the correct one without resending.
    // (BE-NIDLO-AUTH - wrong→right retry within 5-min TTL must succeed.)
    $capturedCode = null;

    $smsService = Mockery::mock(SmsService::class);
    $smsService->shouldReceive('send')
        ->once()
        ->withArgs(function (string $phone, string $message) use (&$capturedCode) {
            preg_match('/code is: (\d{6})/', $message, $m);
            $capturedCode = $m[1] ?? null;

            return true;
        })
        ->andReturn(true);

    $otpService = new OtpService($smsService, Mockery::mock(\App\Services\Auth\EmailOtpSender::class));
    $otpService->requestOtp('+233557560032');

    // First attempt: wrong code (a mistype)
    $wrongResult = $otpService->verifyOtp('+233557560032', '000000');
    expect($wrongResult['success'])->toBeFalse();
    expect($wrongResult['message'])->toContain('Invalid code');

    // The original code must still be in Redis - wrong attempts don't burn it
    expect(Redis::get('otp:phone:+233557560032'))->not()->toBeNull();

    // Second attempt: the correct code, within TTL
    $rightResult = $otpService->verifyOtp('+233557560032', (string) $capturedCode);
    expect($rightResult['success'])->toBeTrue();
    expect($rightResult['message'])->toBe('Phone verified successfully.');
});

it('accepts the correct code 4 minutes after a wrong attempt (within TTL)', function () {
    // Real-device repro of the user-reported bug: wrong code at t=0, then
    // correct code at t≈4min. The 5-min Redis TTL is still alive, so the
    // otpKey is present and the right code should succeed. We simulate
    // elapsed time by manually shortening the otpKey TTL to 60s rather
    // than sleeping the test for 4 minutes. The wrong attempt did NOT
    // delete the key (we asserted that above); this test guards against a
    // future regression where TTL handling changes interact badly with
    // the wrong-then-right sequence.
    $capturedCode = null;

    $smsService = Mockery::mock(SmsService::class);
    $smsService->shouldReceive('send')
        ->once()
        ->withArgs(function (string $phone, string $message) use (&$capturedCode) {
            preg_match('/code is: (\d{6})/', $message, $m);
            $capturedCode = $m[1] ?? null;

            return true;
        })
        ->andReturn(true);

    $otpService = new OtpService($smsService, Mockery::mock(\App\Services\Auth\EmailOtpSender::class));
    $otpService->requestOtp('+233557560032');

    $otpService->verifyOtp('+233557560032', '000000');

    // Simulate ~4 minutes elapsed by re-stamping the otpKey TTL down to
    // 60s - still positive, still within the original 5-min window.
    Redis::expire('otp:phone:+233557560032', 60);
    expect((int) Redis::ttl('otp:phone:+233557560032'))->toBeGreaterThan(0);

    $result = $otpService->verifyOtp('+233557560032', (string) $capturedCode);
    expect($result['success'])->toBeTrue();
    expect($result['message'])->toBe('Phone verified successfully.');
});

it('accepts the correct code after two wrong attempts (still under lockout)', function () {
    // Boundary case: 2 wrongs is still under MAX_FAILED_ATTEMPTS (3), so the
    // 3rd attempt with the correct code must succeed.
    $capturedCode = null;

    $smsService = Mockery::mock(SmsService::class);
    $smsService->shouldReceive('send')
        ->once()
        ->withArgs(function (string $phone, string $message) use (&$capturedCode) {
            preg_match('/code is: (\d{6})/', $message, $m);
            $capturedCode = $m[1] ?? null;

            return true;
        })
        ->andReturn(true);

    $otpService = new OtpService($smsService, Mockery::mock(\App\Services\Auth\EmailOtpSender::class));
    $otpService->requestOtp('+233557560032');

    $otpService->verifyOtp('+233557560032', '000000');
    $otpService->verifyOtp('+233557560032', '111111');

    $result = $otpService->verifyOtp('+233557560032', (string) $capturedCode);
    expect($result['success'])->toBeTrue();
});

it('clears the failed-attempt counter on successful verification', function () {
    // After a wrong→right cycle, the counter must reset so the user has the
    // full 3-fail budget on their NEXT login session - not 2 leftover fails.
    $capturedCode = null;

    $smsService = Mockery::mock(SmsService::class);
    $smsService->shouldReceive('send')
        ->once()
        ->withArgs(function (string $phone, string $message) use (&$capturedCode) {
            preg_match('/code is: (\d{6})/', $message, $m);
            $capturedCode = $m[1] ?? null;

            return true;
        })
        ->andReturn(true);

    $otpService = new OtpService($smsService, Mockery::mock(\App\Services\Auth\EmailOtpSender::class));
    $otpService->requestOtp('+233557560032');

    $otpService->verifyOtp('+233557560032', '000000');
    expect((int) Redis::get('otp_failed:phone:+233557560032'))->toBe(1);

    $otpService->verifyOtp('+233557560032', (string) $capturedCode);

    expect(Redis::get('otp_failed:phone:+233557560032'))->toBeNull();
    expect(Redis::get('otp:phone:+233557560032'))->toBeNull();
});

it('locks out after 3 failed attempts', function () {
    $smsService = Mockery::mock(SmsService::class);
    $smsService->shouldReceive('send')->once()->andReturn(true);

    $otpService = new OtpService($smsService, Mockery::mock(\App\Services\Auth\EmailOtpSender::class));
    $otpService->requestOtp('+233243333333');

    // 3 wrong attempts
    $otpService->verifyOtp('+233243333333', '000001');
    $otpService->verifyOtp('+233243333333', '000002');
    $result = $otpService->verifyOtp('+233243333333', '000003');

    expect($result['success'])->toBeFalse();
    expect($result['message'])->toContain('Too many failed attempts');

    // Further attempts should be locked
    $result = $otpService->verifyOtp('+233243333333', '000004');
    expect($result['success'])->toBeFalse();
    expect($result['message'])->toContain('locked');
});

it('rate limits OTP requests to 3 per hour', function () {
    $smsService = Mockery::mock(SmsService::class);
    $smsService->shouldReceive('send')->times(3)->andReturn(true);

    $otpService = new OtpService($smsService, Mockery::mock(\App\Services\Auth\EmailOtpSender::class));

    $otpService->requestOtp('+233244444444');
    $otpService->requestOtp('+233244444444');
    $otpService->requestOtp('+233244444444');

    $result = $otpService->requestOtp('+233244444444');

    expect($result['success'])->toBeFalse();
    expect($result['message'])->toContain('Too many code requests');
});

it('returns failure when SMS fails to send', function () {
    $smsService = Mockery::mock(SmsService::class);
    $smsService->shouldReceive('send')->once()->andReturn(false);

    $otpService = new OtpService($smsService, Mockery::mock(\App\Services\Auth\EmailOtpSender::class));
    $result = $otpService->requestOtp('+233245555555');

    expect($result['success'])->toBeFalse();
    expect($result['message'])->toContain('Failed to send SMS');
});

it('logs the code and keeps it when the SMS send fails locally', function () {
    $capturedCode = null;
    $smsService = Mockery::mock(SmsService::class);
    $smsService->shouldReceive('send')
        ->once()
        ->withArgs(function (string $phone, string $message) use (&$capturedCode) {
            preg_match('/(\d{6})/', $message, $matches);
            $capturedCode = $matches[1];

            return true;
        })
        ->andReturn(false);
    Log::spy();
    app()['env'] = 'local';

    try {
        $result = (new OtpService($smsService, Mockery::mock(\App\Services\Auth\EmailOtpSender::class)))
            ->requestOtp('+233241234567');
    } finally {
        app()['env'] = 'testing';
    }

    expect($result['success'])->toBeTrue()
        ->and(Redis::get('otp:phone:+233241234567'))->not()->toBeNull();
    Log::shouldHaveReceived('info')
        ->with("Local verification code for +233241234567: {$capturedCode}")
        ->once();
});

it('never logs the code and still rolls back outside local', function () {
    $smsService = Mockery::mock(SmsService::class);
    $smsService->shouldReceive('send')->once()->andReturn(false);
    Log::spy();
    app()['env'] = 'production';

    try {
        $result = (new OtpService($smsService, Mockery::mock(\App\Services\Auth\EmailOtpSender::class)))
            ->requestOtp('+233241234567');
    } finally {
        app()['env'] = 'testing';
    }

    expect($result['success'])->toBeFalse()
        ->and($result['message'])->toBe('Failed to send SMS. Please try again.')
        ->and(Redis::get('otp:phone:+233241234567'))->toBeNull();
    Log::shouldNotHaveReceived('info');
});
