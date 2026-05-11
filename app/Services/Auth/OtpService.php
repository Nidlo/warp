<?php

declare(strict_types=1);

namespace App\Services\Auth;

use App\Services\Sms\SmsService;
use Illuminate\Support\Facades\Redis;

class OtpService
{
    private const OTP_TTL = 300; // 5 minutes

    private const MAX_REQUESTS_PER_HOUR = 3;

    private const REQUEST_WINDOW = 3600; // 1 hour

    private const MAX_FAILED_ATTEMPTS = 3;

    private const LOCKOUT_DURATION = 900; // 15 minutes

    public function __construct(
        private readonly SmsService $smsService,
    ) {}

    /**
     * Request a new OTP for the given phone number.
     *
     * @return array{success: bool, message: string}
     */
    public function requestOtp(string $phone): array
    {
        $phone = $this->normalizePhone($phone);

        // Check lockout
        if ($this->isLockedOut($phone)) {
            $ttl = (int) Redis::ttl($this->lockoutKey($phone));

            return [
                'success' => false,
                'message' => "Too many failed attempts. Try again in {$this->formatMinutes($ttl)}.",
            ];
        }

        // Check rate limit
        if ($this->isRateLimited($phone)) {
            return [
                'success' => false,
                'message' => 'Too many OTP requests. Try again in 1 hour.',
            ];
        }

        $code = $this->generateCode();

        // Store hashed OTP — raw code never persisted; Redis compromise gives only hashes
        Redis::setex($this->otpKey($phone), self::OTP_TTL, hash('sha256', $code));

        // Increment rate limit counter
        $this->incrementRequestCount($phone);

        // Send SMS
        $sent = $this->smsService->send(
            $phone,
            "Your Nidlo verification code is: {$code}. It expires in 5 minutes."
        );

        if (! $sent) {
            return [
                'success' => false,
                'message' => 'Failed to send SMS. Please try again.',
            ];
        }

        return [
            'success' => true,
            'message' => 'Verification code sent.',
        ];
    }

    /**
     * Verify the OTP code for the given phone number.
     *
     * @return array{success: bool, message: string}
     */
    public function verifyOtp(string $phone, string $code): array
    {
        $phone = $this->normalizePhone($phone);

        // Check lockout
        if ($this->isLockedOut($phone)) {
            $ttl = (int) Redis::ttl($this->lockoutKey($phone));

            return [
                'success' => false,
                'message' => "Account locked. Try again in {$this->formatMinutes($ttl)}.",
            ];
        }

        $storedCode = Redis::get($this->otpKey($phone));

        if ($storedCode === null) {
            return [
                'success' => false,
                'message' => 'Verification code expired. Request a new one.',
            ];
        }

        if (! hash_equals((string) $storedCode, hash('sha256', $code))) {
            $lockedOut = $this->incrementFailedAttempts($phone);

            if ($lockedOut) {
                return [
                    'success' => false,
                    'message' => 'Too many failed attempts. Try again in 15 minutes.',
                ];
            }

            $remaining = self::MAX_FAILED_ATTEMPTS - $this->getFailedAttempts($phone);

            return [
                'success' => false,
                'message' => "Invalid code. {$remaining} attempt(s) remaining.",
            ];
        }

        // Success — clean up
        Redis::del($this->otpKey($phone));
        Redis::del($this->failedKey($phone));

        return [
            'success' => true,
            'message' => 'Phone verified successfully.',
        ];
    }

    private function generateCode(): string
    {
        return str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
    }

    private function normalizePhone(string $phone): string
    {
        // Strip spaces/dashes, ensure +233 prefix for Ghana numbers
        $phone = preg_replace('/[\s\-()]/', '', $phone) ?? $phone;

        if (str_starts_with($phone, '0') && strlen($phone) === 10) {
            $phone = '+233'.substr($phone, 1);
        }

        if (str_starts_with($phone, '233') && ! str_starts_with($phone, '+233')) {
            $phone = '+'.$phone;
        }

        return $phone;
    }

    private function isRateLimited(string $phone): bool
    {
        $count = (int) Redis::get($this->rateKey($phone));

        return $count >= self::MAX_REQUESTS_PER_HOUR;
    }

    private function incrementRequestCount(string $phone): void
    {
        $key = $this->rateKey($phone);
        $count = (int) Redis::incr($key);

        if ($count === 1) {
            Redis::expire($key, self::REQUEST_WINDOW);
        }
    }

    private function isLockedOut(string $phone): bool
    {
        return Redis::exists($this->lockoutKey($phone)) > 0;
    }

    private function getFailedAttempts(string $phone): int
    {
        return (int) Redis::get($this->failedKey($phone));
    }

    private function incrementFailedAttempts(string $phone): bool
    {
        $key = $this->failedKey($phone);

        // Atomic INCR + conditional EXPIRE: sets TTL only on first increment so the
        // window isn't reset by concurrent wrong-code requests (Lua runs atomically).
        $lua = <<<'LUA'
local count = redis.call('INCR', KEYS[1])
if count == 1 then
  redis.call('EXPIRE', KEYS[1], ARGV[1])
end
return count
LUA;
        // Redis EVAL signature is `script, numkeys, ...keys, ...args` — the
        // facade stub caps it at 3 params, so PHPStan misreads any LUA call
        // with both KEYS and ARGV as having too many arguments.
        // @phpstan-ignore arguments.count
        $attempts = (int) Redis::eval($lua, 1, $key, (string) self::LOCKOUT_DURATION);

        if ($attempts >= self::MAX_FAILED_ATTEMPTS) {
            Redis::setex($this->lockoutKey($phone), self::LOCKOUT_DURATION, '1');
            Redis::del($this->otpKey($phone));
            Redis::del($key);

            return true;
        }

        return false;
    }

    private function formatMinutes(int $seconds): string
    {
        $minutes = (int) ceil($seconds / 60);

        return $minutes === 1 ? '1 minute' : "{$minutes} minutes";
    }

    private function otpKey(string $phone): string
    {
        return "otp:{$phone}";
    }

    private function rateKey(string $phone): string
    {
        return "otp_rate:{$phone}";
    }

    private function failedKey(string $phone): string
    {
        return "otp_failed:{$phone}";
    }

    private function lockoutKey(string $phone): string
    {
        return "otp_lockout:{$phone}";
    }
}
