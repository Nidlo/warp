<?php

declare(strict_types=1);

namespace App\Services\Auth;

use App\Enums\AdminVerificationMethod;
use App\Models\User;
use App\Services\Notification\ResendMailer;
use App\Services\Sms\SmsService;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\View;

/**
 * QA-AD-AUTH-004 (rev) - Soft three-method admin second-factor cascade.
 * Generates + verifies the Email-OTP and SMS-OTP codes; the TOTP path
 * keeps living in TwoFactorService. The login page uses this service
 * to pick the highest-priority enabled method and run the prompt /
 * fallback flow.
 *
 * Storage shape: Redis SETEX `admin_otp:{method}:{user_id}` → SHA-256
 * of the 6-digit code, TTL 5 minutes. We never store the plaintext so
 * a Redis breach can't be replayed against admins.
 *
 * With APP_ENV=local the email and SMS codes are also written to the
 * log, so admins can sign in without a mail or SMS provider.
 */
class AdminVerificationService
{
    public const CODE_TTL_SECONDS = 300; // 5 minutes

    public const CODE_LENGTH = 6;

    public function __construct(
        private readonly ResendMailer $mailer,
        private readonly SmsService $sms,
    ) {}

    /**
     * Decide which method to prompt for first. Returns the highest-priority
     * enabled method, or null when the admin has none - in which case the
     * login page skips the second-factor step and the soft banner nags
     * them later.
     */
    /**
     * The second factor every admin login must pass. Admins who have not
     * set one up get a one-time code by email (or SMS without an email),
     * so a stolen password alone never opens the panel. Null only when
     * the admin has neither, and then they cannot sign in.
     */
    public function requiredMethodFor(User $user): ?AdminVerificationMethod
    {
        return $this->defaultMethodFor($user)
            ?? ($user->email ? AdminVerificationMethod::Email : null)
            ?? ($user->phone ? AdminVerificationMethod::Sms : null);
    }

    public function defaultMethodFor(User $user): ?AdminVerificationMethod
    {
        $methods = $user->enabledAdminVerificationMethods();
        if ($methods === []) {
            return null;
        }

        // Already in priority order from the model helper, but sort
        // defensively so a refactor on the model side can't silently
        // break the cascade contract here.
        usort(
            $methods,
            fn (AdminVerificationMethod $a, AdminVerificationMethod $b): int => $a->priority() <=> $b->priority(),
        );

        return $methods[0];
    }

    /**
     * Generate a 6-digit code, stash its SHA-256 in Redis with a 5-min
     * TTL, and dispatch it via the requested channel. Returns the
     * plaintext code so callers can include it in test assertions -
     * production code never logs it.
     */
    public function sendCode(User $user, AdminVerificationMethod $method): string
    {
        $code = $this->generateCode();
        $key = $this->cacheKey($method, $user);

        Redis::setex($key, self::CODE_TTL_SECONDS, hash('sha256', $code));

        if ($method !== AdminVerificationMethod::Totp && app()->environment('local')) {
            Log::info("Local admin {$method->value} code for {$user->email}: {$code}");
        }

        match ($method) {
            AdminVerificationMethod::Email => $this->dispatchEmail($user, $code),
            AdminVerificationMethod::Sms => $this->dispatchSms($user, $code),
            AdminVerificationMethod::Totp => null, // TOTP has no out-of-band send
        };

        return $code;
    }

    /**
     * Constant-time verify the code against the SHA-256 stored in Redis.
     * Deletes the key on success so a leaked code can't be replayed
     * within its 5-min window.
     */
    public function verifyCode(User $user, AdminVerificationMethod $method, string $candidate): bool
    {
        if ($method === AdminVerificationMethod::Totp) {
            // TOTP verification lives in TwoFactorService - this method is
            // only for the email/sms one-time codes.
            return false;
        }

        $candidate = trim($candidate);
        if (! preg_match('/^\d{'.self::CODE_LENGTH.'}$/', $candidate)) {
            return false;
        }

        $key = $this->cacheKey($method, $user);
        $stored = Redis::get($key);
        if (! is_string($stored) || $stored === '') {
            return false;
        }

        if (! hash_equals($stored, hash('sha256', $candidate))) {
            return false;
        }

        Redis::del($key);

        return true;
    }

    private function generateCode(): string
    {
        return str_pad((string) random_int(0, 999999), self::CODE_LENGTH, '0', STR_PAD_LEFT);
    }

    private function cacheKey(AdminVerificationMethod $method, User $user): string
    {
        return "admin_otp:{$method->value}:{$user->getKey()}";
    }

    private function dispatchEmail(User $user, string $code): void
    {
        if ($user->email === null) {
            Log::warning('AdminVerificationService::dispatchEmail skipped - no email on user', ['user_id' => $user->id]);

            return;
        }

        $html = View::make('emails.admin-otp', [
            'code' => $code,
            'ttlMinutes' => (int) (self::CODE_TTL_SECONDS / 60),
            'recipientName' => $user->getFilamentName(),
        ])->render();

        $this->mailer->send(
            $user->email,
            'Your Nidlo admin login code',
            $html,
            null, // Login codes don't carry an unsubscribe header - these are transactional, not marketing.
            'admin_login_code',
        );
    }

    private function dispatchSms(User $user, string $code): void
    {
        if ($user->phone === null) {
            Log::warning('AdminVerificationService::dispatchSms skipped - no phone on user', ['user_id' => $user->id]);

            return;
        }

        $body = "Your Nidlo admin code is: {$code}. Expires in 5 minutes. Do not share it.";
        $this->sms->send($user->phone, $body, 'admin_login_code', $user->id);
    }
}
