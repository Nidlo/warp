<?php

declare(strict_types=1);

namespace App\GraphQL\Mutations;

use App\Models\User;
use App\Services\Auth\AuthService;
use App\Services\Auth\OtpService;
use App\Services\Auth\PhoneValidationService;
use App\Services\Messaging\PhoneVerification\VerificationCodeSender;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

/**
 * Step 1 of changing a phone or email: send a one-time code to the NEW
 * value. Nothing on the account changes until that code is confirmed.
 */
final readonly class RequestContactChange
{
    public function __construct(
        private OtpService $otpService,
        private AuthService $authService,
        private PhoneValidationService $phoneValidation,
        private VerificationCodeSender $codeSender,
    ) {}

    /**
     * @param  array{channel: string, value: string}  $args
     * @return array{success: bool, message: string}
     */
    public function __invoke(mixed $root, array $args): array
    {
        /** @var User $user */
        $user = Auth::user();
        $channel = $args['channel'];
        $raw = trim($args['value']);

        if ($channel === 'PHONE' && ! $this->phoneValidation->isValid($raw)) {
            throw ValidationException::withMessages([
                'value' => ['Please enter a valid phone number for an active country.'],
            ]);
        }
        if ($channel === 'EMAIL' && filter_var($raw, FILTER_VALIDATE_EMAIL) === false) {
            throw ValidationException::withMessages([
                'value' => ['Please enter a valid email address.'],
            ]);
        }

        $value = $this->authService->normalizeContact($channel, $raw);
        $this->authService->assertContactAvailable($user, $channel, $value);

        return $channel === 'PHONE'
            ? $this->otpService->requestOtp($value, $this->codeSender)
            : $this->otpService->requestEmailOtp($value);
    }
}
