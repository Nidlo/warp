<?php

declare(strict_types=1);

namespace App\Services\Auth;

use App\Services\Messaging\PhoneVerification\VerificationCodeSender;
use App\Services\Sms\SmsService;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redis;

class OtpService
{
    private const PHONE_OTP_TTL = 300; // 5 minutes

    private const MAX_REQUESTS_PER_HOUR = 3;

    private const REQUEST_WINDOW = 3600; // 1 hour

    private const PHONE_MAX_FAILED_ATTEMPTS = 3;

    private const PHONE_LOCKOUT_DURATION = 900; // 15 minutes

    // Channel discriminators for Redis key prefixes. Lets the email and
    // phone OTP flows share lockout / rate-limit / hashed-code-at-rest
    // logic without their state ever colliding (otp:phone:+233... and
    // otp:email:ama@... live in separate namespaces).
    private const CHANNEL_PHONE = 'phone';

    private const CHANNEL_EMAIL = 'email';

    public function __construct(
        private readonly SmsService $smsService,
        private readonly EmailOtpSender $emailSender,
    ) {}

    /**
     * Request a new OTP for the given phone number. Without a sender it goes
     * by SMS; with one, through the sender's paid fallback chain. With
     * APP_ENV=local the code is written to the log and counts as sent, so
     * phone codes work without SMS credentials.
     *
     * @return array{success: bool, message: string}
     */
    public function requestOtp(string $phone, ?VerificationCodeSender $via = null): array
    {
        $phone = $this->normalizePhone($phone);

        $gate = $this->checkRequestGates($phone, self::CHANNEL_PHONE);
        if ($gate !== null) {
            return $gate;
        }

        $code = $this->generateCode();
        $this->storeCode(self::CHANNEL_PHONE, $phone, $code);

        $sent = $via !== null
            ? $via->send($phone, $code)
            : $this->smsService->send(
                $phone,
                "Your Nidlo verification code is: {$code}. It expires in 5 minutes.",
                'otp',
            );

        if (app()->environment('local')) {
            Log::info("Local verification code for {$phone}: {$code}");
            $sent = true;
        }

        if (! $sent) {
            // Send failed: wipe the stored code AND refund the rate-limit
            // tick. The user-reported scenario this closes: a delayed
            // SMS / email delivery arriving after we already told the
            // user "failed" would otherwise leave a valid code in
            // Redis. Truthful failure = no live code, full retry budget.
            $this->rollbackStoredCode(self::CHANNEL_PHONE, $phone);

            return [
                'success' => false,
                'message' => $via !== null
                    ? "We couldn't send a code right now. Try again in a few minutes."
                    : 'Failed to send SMS. Please try again.',
            ];
        }

        return [
            'success' => true,
            'message' => 'Verification code sent.',
        ];
    }

    /**
     * Verify the OTP code for the given phone number (SMS channel).
     *
     * @return array{success: bool, message: string}
     */
    public function verifyOtp(string $phone, string $code): array
    {
        $phone = $this->normalizePhone($phone);

        return $this->verifyCode(self::CHANNEL_PHONE, $phone, $code);
    }

    /**
     * Request a new OTP for the given email address (email channel).
     *
     * @return array{success: bool, message: string}
     */
    public function requestEmailOtp(string $email): array
    {
        $email = mb_strtolower(trim($email));

        $gate = $this->checkRequestGates($email, self::CHANNEL_EMAIL);
        if ($gate !== null) {
            return $gate;
        }

        $testCode = $this->testCodeFor($email);
        $code = $testCode ?? $this->generateCode();
        $this->storeCode(self::CHANNEL_EMAIL, $email, $code);

        $sent = $testCode !== null || $this->emailSender->send($email, $code);

        if (! $sent) {
            $this->rollbackStoredCode(self::CHANNEL_EMAIL, $email);

            return [
                'success' => false,
                'message' => "We couldn't send the code. Try again.",
            ];
        }

        return [
            'success' => true,
            'message' => 'Verification code sent to your email.',
        ];
    }

    /**
     * Verify the OTP code for the given email address (email channel).
     *
     * @return array{success: bool, message: string}
     */
    public function verifyEmailOtp(string $email, string $code): array
    {
        $email = mb_strtolower(trim($email));

        return $this->verifyCode(self::CHANNEL_EMAIL, $email, $code);
    }

    /**
     * Shared request-gate check: lockout + rate-limit. Returns a payload
     * the caller should return verbatim when blocked, or null when the
     * request is allowed to proceed.
     *
     * @return array{success: bool, message: string}|null
     */
    private function checkRequestGates(string $handle, string $channel): ?array
    {
        if ($this->isLockedOut($channel, $handle)) {
            $ttl = (int) Redis::ttl($this->lockoutKey($channel, $handle));

            return [
                'success' => false,
                'message' => "Too many failed attempts. Try again in {$this->formatMinutes($ttl)}.",
            ];
        }

        if ($this->isRateLimited($channel, $handle)) {
            return [
                'success' => false,
                'message' => 'Too many code requests. Try again in 1 hour.',
            ];
        }

        return null;
    }

    /**
     * Persist a hashed OTP under the channel-scoped key + bump the
     * channel-scoped request counter. Keeps storage and counting in one
     * place so request paths can't drift out of sync.
     */
    private function storeCode(string $channel, string $handle, string $code): void
    {
        Redis::setex(
            $this->otpKey($channel, $handle),
            $this->codeTtl($channel),
            hash('sha256', $code),
        );
        $this->incrementRequestCount($channel, $handle);
    }

    /**
     * Inverse of storeCode - wipe the stored hashed code AND decrement
     * the request counter. Called when the SMS / email send fails, so a
     * delayed real-world delivery can't be replayed and the user's
     * rate-limit budget isn't burned by a network blip we caused.
     *
     * Counter goes back by ONE (or to zero, never below). If the
     * counter happens to already be zero we leave the TTL alone - the
     * window-expiry semantics matter more than the integer value.
     */
    private function rollbackStoredCode(string $channel, string $handle): void
    {
        Redis::del($this->otpKey($channel, $handle));

        $rateKey = $this->rateKey($channel, $handle);
        $current = (int) Redis::get($rateKey);
        if ($current > 1) {
            Redis::decr($rateKey);
        } elseif ($current === 1) {
            // Last increment came from THIS attempt; clearing the key
            // (rather than decrementing to 0) drops the TTL too so a
            // fresh request starts a fresh 1-hour window.
            Redis::del($rateKey);
        }
    }

    /**
     * Channel-agnostic verify path: lockout check, code compare with
     * timing-safe equality, lockout-on-failure, cleanup-on-success.
     *
     * @return array{success: bool, message: string}
     */
    private function verifyCode(string $channel, string $handle, string $code): array
    {
        if ($this->isLockedOut($channel, $handle)) {
            $ttl = (int) Redis::ttl($this->lockoutKey($channel, $handle));
            $this->logBranch('locked', $channel, $handle, ['lockout_ttl_seconds' => $ttl]);

            return [
                'success' => false,
                'message' => "Account locked. Try again in {$this->formatMinutes($ttl)}.",
            ];
        }

        $storedCode = Redis::get($this->otpKey($channel, $handle));

        if ($storedCode === null) {
            $this->logBranch('expired', $channel, $handle, [
                'otp_key_present' => false,
                'fails_counter' => $this->getFailedAttempts($channel, $handle),
            ]);

            return [
                'success' => false,
                'message' => 'Verification code expired. Request a new one.',
            ];
        }

        if (! hash_equals((string) $storedCode, hash('sha256', $code))) {
            $lockedOut = $this->incrementFailedAttempts($channel, $handle);

            if ($lockedOut) {
                $this->logBranch('lockout_triggered', $channel, $handle, [
                    'fails_counter' => $this->maxFailedAttempts($channel),
                ]);

                return [
                    'success' => false,
                    'message' => "Too many failed attempts. Try again in {$this->formatMinutes($this->lockoutDuration($channel))}.",
                ];
            }

            $remaining = $this->maxFailedAttempts($channel) - $this->getFailedAttempts($channel, $handle);
            $this->logBranch('wrong_code', $channel, $handle, [
                'fails_counter' => $this->getFailedAttempts($channel, $handle),
                'remaining_attempts' => $remaining,
            ]);

            return [
                'success' => false,
                'message' => "Invalid code. {$remaining} attempt(s) remaining.",
            ];
        }

        Redis::del($this->otpKey($channel, $handle));
        Redis::del($this->failedKey($channel, $handle));
        $this->logBranch('success', $channel, $handle, []);

        return [
            'success' => true,
            'message' => $channel === self::CHANNEL_EMAIL
                ? 'Email verified successfully.'
                : 'Phone verified successfully.',
        ];
    }

    /**
     * Debug-only telemetry for the verify branch tree. Emits one line
     * per call so a real-device "OTP says expired after one wrong
     * attempt" report can be traced from the log instead of guessed at.
     * Gated by `app.debug` so production tails don't see OTP-shaped
     * noise. The handle is hashed (first 8 sha256 chars) - enough to
     * correlate calls without writing raw phones or emails to logs.
     *
     * @param  array<string, mixed>  $context
     */
    private function logBranch(string $branch, string $channel, string $handle, array $context): void
    {
        if (! config('app.debug')) {
            return;
        }

        Log::debug('OtpService.verify', array_merge([
            'branch' => $branch,
            'channel' => $channel,
            'handle_hash' => substr(hash('sha256', $handle), 0, 8),
        ], $context));
    }

    /**
     * The fixed e2e code for an address on the test email domain. Only when
     * APP_ENV is testing; null everywhere else, so the code is never
     * predictable in a real environment.
     */
    private function testCodeFor(string $email): ?string
    {
        $domain = config('auth.otp.test_email_domain');
        $code = config('auth.otp.test_code');

        if (! app()->environment('testing') || ! is_string($domain) || $domain === ''
            || ! is_string($code) || preg_match('/^\d{6}$/', $code) !== 1) {
            return null;
        }

        return str_ends_with($email, '@'.mb_strtolower($domain)) ? $code : null;
    }

    private function generateCode(): string
    {
        return str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
    }

    /** Strips spacing and gives Ghana numbers their +233 prefix, as phones are stored. */
    public function normalizePhone(string $phone): string
    {
        $phone = preg_replace('/[\s\-()]/', '', $phone) ?? $phone;

        if (str_starts_with($phone, '0') && strlen($phone) === 10) {
            $phone = '+233'.substr($phone, 1);
        }

        if (str_starts_with($phone, '233') && ! str_starts_with($phone, '+233')) {
            $phone = '+'.$phone;
        }

        return $phone;
    }

    private function isRateLimited(string $channel, string $handle): bool
    {
        $count = (int) Redis::get($this->rateKey($channel, $handle));

        return $count >= self::MAX_REQUESTS_PER_HOUR;
    }

    private function incrementRequestCount(string $channel, string $handle): void
    {
        $key = $this->rateKey($channel, $handle);
        $count = (int) Redis::incr($key);

        if ($count === 1) {
            Redis::expire($key, self::REQUEST_WINDOW);
        }
    }

    private function isLockedOut(string $channel, string $handle): bool
    {
        return Redis::exists($this->lockoutKey($channel, $handle)) > 0;
    }

    private function getFailedAttempts(string $channel, string $handle): int
    {
        return (int) Redis::get($this->failedKey($channel, $handle));
    }

    private function incrementFailedAttempts(string $channel, string $handle): bool
    {
        $key = $this->failedKey($channel, $handle);

        // Atomic INCR + conditional EXPIRE: sets TTL only on first increment so the
        // window isn't reset by concurrent wrong-code requests (Lua runs atomically).
        $lua = <<<'LUA'
local count = redis.call('INCR', KEYS[1])
if count == 1 then
  redis.call('EXPIRE', KEYS[1], ARGV[1])
end
return count
LUA;
        // Redis EVAL signature is `script, numkeys, ...keys, ...args` - the
        // facade stub caps it at 3 params, so PHPStan misreads any LUA call
        // with both KEYS and ARGV as having too many arguments.
        // @phpstan-ignore arguments.count
        $attempts = (int) Redis::eval($lua, 1, $key, (string) $this->lockoutDuration($channel));

        if ($attempts >= $this->maxFailedAttempts($channel)) {
            Redis::setex($this->lockoutKey($channel, $handle), $this->lockoutDuration($channel), '1');
            Redis::del($this->otpKey($channel, $handle));
            Redis::del($key);

            return true;
        }

        return false;
    }

    /**
     * Seconds a stored code stays valid. Email codes follow
     * config('auth.otp.ttl'); phone codes keep their fixed lifetime.
     */
    private function codeTtl(string $channel): int
    {
        return $channel === self::CHANNEL_EMAIL ? (int) config('auth.otp.ttl') : self::PHONE_OTP_TTL;
    }

    private function maxFailedAttempts(string $channel): int
    {
        return $channel === self::CHANNEL_EMAIL ? (int) config('auth.otp.max_attempts') : self::PHONE_MAX_FAILED_ATTEMPTS;
    }

    private function lockoutDuration(string $channel): int
    {
        return $channel === self::CHANNEL_EMAIL ? (int) config('auth.otp.lockout_seconds') : self::PHONE_LOCKOUT_DURATION;
    }

    private function formatMinutes(int $seconds): string
    {
        $minutes = (int) ceil($seconds / 60);

        return $minutes === 1 ? '1 minute' : "{$minutes} minutes";
    }

    private function otpKey(string $channel, string $handle): string
    {
        return "otp:{$channel}:{$handle}";
    }

    private function rateKey(string $channel, string $handle): string
    {
        return "otp_rate:{$channel}:{$handle}";
    }

    private function failedKey(string $channel, string $handle): string
    {
        return "otp_failed:{$channel}:{$handle}";
    }

    private function lockoutKey(string $channel, string $handle): string
    {
        return "otp_lockout:{$channel}:{$handle}";
    }
}
