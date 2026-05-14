<?php

declare(strict_types=1);

namespace App\GraphQL\Mutations;

use App\Services\Auth\AuthService;
use App\Services\Auth\SocialAuthService;
use GraphQL\Error\Error;

final readonly class SocialLogin
{
    public function __construct(
        private SocialAuthService $socialAuthService,
        private AuthService $authService,
    ) {}

    /**
     * @param  array{provider: string, token: string, invitationToken?: ?string}  $args
     * @return array{token: ?string, user: \App\Models\User, isNew: bool, claimedOrdersCount: int, claimedMeasurementsCount: int}
     */
    public function __invoke(mixed $root, array $args): array
    {
        $provider = strtolower(trim($args['provider']));
        $token = trim($args['token']);

        if (! in_array($provider, ['google', 'apple'], true)) {
            throw new Error('Unsupported provider. Use "google" or "apple".');
        }

        $socialUser = $this->socialAuthService->verify($provider, $token);

        $invitationToken = isset($args['invitationToken']) ? trim((string) $args['invitationToken']) : null;
        $invitationToken = $invitationToken === '' ? null : $invitationToken;

        $authResult = $this->authService->findOrCreateBySocialProvider(
            provider: $provider,
            providerId: $socialUser['id'],
            email: $socialUser['email'],
            firstName: $socialUser['first_name'],
            lastName: $socialUser['last_name'],
            invitationToken: $invitationToken,
        );

        $authToken = $this->authService->loginSession($authResult['user']);

        return [
            'token' => $authToken,
            'user' => $authResult['user'],
            'isNew' => $authResult['is_new'],
            'claimedOrdersCount' => $authResult['claimed']['orders'],
            'claimedMeasurementsCount' => $authResult['claimed']['measurements'],
        ];
    }
}
