<?php

declare(strict_types=1);

namespace App\GraphQL\Mutations;

use App\Services\Auth\AuthService;
use App\Services\Auth\OtpService;
use GraphQL\Error\Error;

final readonly class VerifyOtp
{
    public function __construct(
        private OtpService $otpService,
        private AuthService $authService,
    ) {}

    /**
     * @param  array{}  $args
     * @return array{token: string, user: \App\Models\User, isNew: bool}
     */
    public function __invoke(mixed $root, array $args): array
    {
        $phone = trim($args['phone']);
        $code = trim($args['code']);

        if (strlen($code) !== 6 || ! ctype_digit($code)) {
            throw new Error('Verification code must be 6 digits.');
        }

        $result = $this->otpService->verifyOtp($phone, $code);

        if (! $result['success']) {
            throw new Error($result['message']);
        }

        $authResult = $this->authService->findOrCreateByPhone($phone);
        $token = $this->authService->loginSession($authResult['user']);

        return [
            'token' => $token,
            'user' => $authResult['user'],
            'isNew' => $authResult['is_new'],
        ];
    }
}
