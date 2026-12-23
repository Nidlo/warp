<?php

declare(strict_types=1);

namespace App\GraphQL\Queries;

final class AuthOptions
{
    /**
     * @return array{legacyPhoneLogin: bool}
     */
    public function __invoke(): array
    {
        return ['legacyPhoneLogin' => (bool) config('auth.otp.legacy_phone_login')];
    }
}
