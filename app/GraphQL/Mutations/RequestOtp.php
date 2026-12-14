<?php

declare(strict_types=1);

namespace App\GraphQL\Mutations;

use App\Models\User;
use App\Services\Auth\AuthService;
use App\Services\Auth\OtpService;
use App\Services\Auth\PhoneValidationService;
use GraphQL\Error\Error;
use Illuminate\Support\Facades\RateLimiter;

final readonly class RequestOtp
{
    /**
     * Per-phone-per-hour cap. Each successful requestOtp burns one
     * SMS at real cost (~₵0.05-0.10 / Arkesel-Hubtel). The binding
     * constraint against (a) SMS-budget burn from rotating phones
     * and (b) SMS-bombing a single victim is THIS cap, not the
     * GraphQL @throttle (which is keyed per-IP and trivially
     * bypassed by botnet IP rotation). Belt-and-braces: the same
     * cap is enforced in OtpService::isRateLimited as a defence-in-
     * depth check after this short-circuit. (BE-H7)
     */
    private const PHONE_MAX_ATTEMPTS = 3;

    private const PHONE_DECAY_SECONDS = 60 * 60;

    public const PHONE_LOGIN_ENDED = 'Phone sign-in has ended. Continue with email, Google or Apple.';

    public const USE_EMAIL_INSTEAD = 'Sign in with your email instead.';

    public function __construct(
        private OtpService $otpService,
        private PhoneValidationService $phoneValidation,
        private AuthService $authService,
    ) {}

    /**
     * Phone codes are a legacy sign-in path: only while
     * auth.otp.legacy_phone_login is on, and only for an existing account
     * with no verified email. An unknown number gets the same success
     * answer without an SMS, so the response never reveals whether a
     * number has an account and no new account can start by phone.
     *
     * @param  array{phone: string}  $args
     * @return array{success: bool, message: string}
     */
    public function __invoke(mixed $root, array $args): array
    {
        if (! config('auth.otp.legacy_phone_login')) {
            throw new Error(self::PHONE_LOGIN_ENDED);
        }

        $phone = trim($args['phone']);

        if (! $this->phoneValidation->isValid($phone)) {
            throw new Error('Please enter a valid phone number for an active country.');
        }

        $normalized = PhoneValidationService::normalize($phone);
        if (User::withTrashed()->where('phone', $normalized)->whereNotNull('email_verified_at')->exists()) {
            throw new Error(self::USE_EMAIL_INSTEAD);
        }

        if ($this->authService->legacyPhoneAccount($phone) === null) {
            return ['success' => true, 'message' => 'Verification code sent.'];
        }

        // Per-phone short-circuit BEFORE we hand off to OtpService -
        // saves a Redis round-trip + an SMS attempt on every overflow
        // call, AND emits a friendly Error (vs OtpService's
        // {success:false,message:...}) so the frontend handles it the
        // same way as the GraphQL @throttle backstop.
        $rateKey = 'otp:phone:'.$normalized;
        if (RateLimiter::tooManyAttempts($rateKey, self::PHONE_MAX_ATTEMPTS)) {
            $secondsLeft = RateLimiter::availableIn($rateKey);
            $minutes = max(1, (int) ceil($secondsLeft / 60));

            throw new Error(
                "Too many code requests for this number. Please try again in {$minutes} minute"
                .($minutes === 1 ? '' : 's').'.'
            );
        }

        $result = $this->otpService->requestOtp($phone);

        // Only count successful attempts against the limiter. SMS-
        // gateway failures (Arkesel/Hubtel down) shouldn't penalise
        // the user - they didn't get an SMS, they should be able to
        // retry. OtpService already increments its own per-phone
        // counter on the success path; this hit is the resolver-
        // layer mirror.
        if ($result['success'] === true) {
            RateLimiter::hit($rateKey, self::PHONE_DECAY_SECONDS);
        }

        return $result;
    }
}
