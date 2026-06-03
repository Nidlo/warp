<?php

declare(strict_types=1);

namespace App\GraphQL\Mutations;

use App\Services\Auth\OtpService;
use GraphQL\Error\Error;
use Illuminate\Support\Facades\RateLimiter;

final readonly class RequestEmailOtp
{
    /**
     * Per-email-per-hour cap. Each successful requestEmailOtp burns
     * one Resend send (cheap but not free, and Gmail / Outlook will
     * spam-fold us if any one inbox sees too many transactional
     * codes in a row). Mirror of RequestOtp::PHONE_MAX_ATTEMPTS.
     */
    private const EMAIL_MAX_ATTEMPTS = 3;

    private const EMAIL_DECAY_SECONDS = 60 * 60;

    public function __construct(
        private OtpService $otpService,
    ) {}

    /**
     * @param  array{email: string}  $args
     * @return array{success: bool, message: string}
     */
    public function __invoke(mixed $root, array $args): array
    {
        $email = trim($args['email']);

        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw new Error('Please enter a valid email address.');
        }

        $normalised = mb_strtolower($email);

        // Per-email short-circuit before we hand off to OtpService.
        // Saves a Redis round-trip + a Resend send on every overflow
        // call, and emits a friendly Error so the frontend handles it
        // the same way as the GraphQL @throttle backstop. (Mirrors
        // BE-H7 behaviour for the phone path.)
        $rateKey = 'otp:email:'.$normalised;
        if (RateLimiter::tooManyAttempts($rateKey, self::EMAIL_MAX_ATTEMPTS)) {
            $secondsLeft = RateLimiter::availableIn($rateKey);
            $minutes = max(1, (int) ceil($secondsLeft / 60));

            throw new Error(
                "Too many code requests for this email. Please try again in {$minutes} minute"
                .($minutes === 1 ? '' : 's').'.'
            );
        }

        $result = $this->otpService->requestEmailOtp($email);

        // Only count successful sends against the limiter. Resend
        // downtime shouldn't penalise the user.
        if ($result['success'] === true) {
            RateLimiter::hit($rateKey, self::EMAIL_DECAY_SECONDS);
        }

        return $result;
    }
}
