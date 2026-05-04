<?php

declare(strict_types=1);

use App\Services\Auth\OtpService;
use App\Services\Sms\SmsService;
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

    $otpService = new OtpService($smsService);
    $result = $otpService->requestOtp('+233241234567');

    expect($result['success'])->toBeTrue();
    expect($result['message'])->toBe('Verification code sent.');
    expect(Redis::get('otp:+233241234567'))->not()->toBeNull();
});

it('normalizes Ghana phone numbers', function () {
    $smsService = Mockery::mock(SmsService::class);
    $smsService->shouldReceive('send')
        ->once()
        ->andReturn(true);

    $otpService = new OtpService($smsService);

    // Local format (0241234567) should normalize to +233241234567
    $result = $otpService->requestOtp('0241234567');

    expect($result['success'])->toBeTrue();
    expect(Redis::get('otp:+233241234567'))->not()->toBeNull();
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

    $otpService = new OtpService($smsService);
    $otpService->requestOtp('+233241234567');

    $result = $otpService->verifyOtp('+233241234567', (string) $capturedCode);

    expect($result['success'])->toBeTrue();
    expect($result['message'])->toBe('Phone verified successfully.');
    expect(Redis::get('otp:+233241234567'))->toBeNull();
});

it('rejects an invalid OTP code', function () {
    $smsService = Mockery::mock(SmsService::class);
    $smsService->shouldReceive('send')->once()->andReturn(true);

    $otpService = new OtpService($smsService);
    $otpService->requestOtp('+233241111111');

    $result = $otpService->verifyOtp('+233241111111', '000000');

    expect($result['success'])->toBeFalse();
    expect($result['message'])->toContain('Invalid code');
});

it('rejects expired OTP', function () {
    $smsService = Mockery::mock(SmsService::class);

    $otpService = new OtpService($smsService);

    // No OTP stored — simulates expiration
    $result = $otpService->verifyOtp('+233242222222', '123456');

    expect($result['success'])->toBeFalse();
    expect($result['message'])->toContain('expired');
});

it('locks out after 3 failed attempts', function () {
    $smsService = Mockery::mock(SmsService::class);
    $smsService->shouldReceive('send')->once()->andReturn(true);

    $otpService = new OtpService($smsService);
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

    $otpService = new OtpService($smsService);

    $otpService->requestOtp('+233244444444');
    $otpService->requestOtp('+233244444444');
    $otpService->requestOtp('+233244444444');

    $result = $otpService->requestOtp('+233244444444');

    expect($result['success'])->toBeFalse();
    expect($result['message'])->toContain('Too many OTP requests');
});

it('returns failure when SMS fails to send', function () {
    $smsService = Mockery::mock(SmsService::class);
    $smsService->shouldReceive('send')->once()->andReturn(false);

    $otpService = new OtpService($smsService);
    $result = $otpService->requestOtp('+233245555555');

    expect($result['success'])->toBeFalse();
    expect($result['message'])->toContain('Failed to send SMS');
});
