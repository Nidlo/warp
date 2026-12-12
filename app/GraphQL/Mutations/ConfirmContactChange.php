<?php

declare(strict_types=1);

namespace App\GraphQL\Mutations;

use App\Models\User;
use App\Services\Auth\AuthService;
use App\Services\Auth\OtpService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

/**
 * Step 2 of changing a phone or email: the code sent to the new value
 * proves the user owns it, and only then is it stored as verified.
 */
final readonly class ConfirmContactChange
{
    public function __construct(
        private OtpService $otpService,
        private AuthService $authService,
    ) {}

    /**
     * @param  array{channel: string, value: string, code: string}  $args
     */
    public function __invoke(mixed $root, array $args): User
    {
        /** @var User $user */
        $user = Auth::user();
        $channel = $args['channel'];
        $value = $this->authService->normalizeContact($channel, $args['value']);

        $result = $channel === 'PHONE'
            ? $this->otpService->verifyOtp($value, $args['code'])
            : $this->otpService->verifyEmailOtp($value, $args['code']);

        if (! $result['success']) {
            throw ValidationException::withMessages(['code' => [$result['message']]]);
        }

        return $this->authService->applyVerifiedContact($user, $channel, $value);
    }
}
