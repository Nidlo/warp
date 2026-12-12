<?php

declare(strict_types=1);

namespace App\Services\Auth;

use Firebase\JWT\JWK;
use Firebase\JWT\JWT;
use GraphQL\Error\Error;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class SocialAuthService
{
    /**
     * Verify a social provider token and extract user data.
     *
     * @return array{id: string, email: ?string, first_name: ?string, last_name: ?string}
     */
    public function verify(string $provider, string $token): array
    {
        $testIdentity = $this->testIdentity($token);
        if ($testIdentity !== null) {
            return $testIdentity;
        }

        return match ($provider) {
            'google' => $this->verifyGoogle($token),
            'apple' => $this->verifyApple($token),
            default => throw new Error("Unsupported provider: {$provider}"),
        };
    }

    /**
     * e2e stand-in for a provider token: `test:<email>` on the test email
     * domain signs in as that verified address. Only when APP_ENV is
     * testing; null everywhere else.
     *
     * @return array{id: string, email: ?string, first_name: ?string, last_name: ?string}|null
     */
    private function testIdentity(string $token): ?array
    {
        $domain = config('auth.otp.test_email_domain');

        if (! app()->environment('testing') || ! is_string($domain) || $domain === '' || ! str_starts_with($token, 'test:')) {
            return null;
        }

        $email = mb_strtolower(substr($token, 5));
        if (! str_ends_with($email, '@'.mb_strtolower($domain)) || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return null;
        }

        return [
            'id' => 'test-'.substr(hash('sha256', $email), 0, 24),
            'email' => $email,
            'first_name' => 'Test',
            'last_name' => null,
        ];
    }

    /**
     * Verify a Google token (id_token, or the access_token the PWA's
     * implicit flow returns) and extract user data.
     *
     * Both kinds go through Google's tokeninfo endpoint, which reports the
     * client the token was issued to. A token minted for any other app is
     * refused: otherwise a site that obtained a user's Google token could
     * sign in to Nidlo as that user. The email is returned only when Google
     * says it is verified.
     *
     * @return array{id: string, email: ?string, first_name: ?string, last_name: ?string}
     */
    private function verifyGoogle(string $token): array
    {
        $expectedClientId = config('services.google.client_id');
        if (! is_string($expectedClientId) || $expectedClientId === '') {
            Log::error('Google sign-in attempted without services.google.client_id configured');
            throw new Error('Google sign-in is not available right now.');
        }

        try {
            // id_tokens are JWTs (three dot-separated parts); access tokens are opaque.
            $isIdToken = substr_count($token, '.') === 2;

            $response = Http::get('https://oauth2.googleapis.com/tokeninfo', [
                $isIdToken ? 'id_token' : 'access_token' => $token,
            ]);

            if (! $response->successful()) {
                throw new Error('Invalid Google token.');
            }

            $info = $response->json();

            $audience = $info['aud'] ?? $info['azp'] ?? null;
            if ($audience !== $expectedClientId) {
                throw new Error('Google token audience mismatch.');
            }

            // `sub` is the canonical Google user id - refuse to mint a Nidlo
            // account if it's missing rather than letting `null` propagate
            // and become an empty `google_id`.
            if (! isset($info['sub']) || $info['sub'] === '') {
                throw new Error('Invalid Google token payload.');
            }

            // Access-token tokeninfo carries no names; fetch them best-effort.
            $profile = $isIdToken ? $info : $this->googleProfile($token);

            $firstName = $profile['given_name'] ?? null;
            $lastName = $profile['family_name'] ?? null;

            if ($firstName === null && isset($profile['name'])) {
                $parts = explode(' ', (string) $profile['name'], 2);
                $firstName = $parts[0];
                $lastName = $parts[1] ?? null;
            }

            return [
                'id' => (string) $info['sub'],
                'email' => $this->isVerifiedFlag($info['email_verified'] ?? null)
                    ? ($info['email'] ?? null)
                    : null,
                'first_name' => $firstName,
                'last_name' => $lastName,
            ];
        } catch (Error $e) {
            throw $e;
        } catch (\Throwable $e) {
            Log::error('Google auth verification failed', ['error' => $e->getMessage()]);
            throw new Error('Could not verify Google credentials.');
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function googleProfile(string $accessToken): array
    {
        $response = Http::withToken($accessToken)
            ->get('https://www.googleapis.com/oauth2/v3/userinfo');

        return $response->successful() ? (array) $response->json() : [];
    }

    /**
     * Providers send `email_verified` as a boolean or as the string "true".
     */
    private function isVerifiedFlag(mixed $flag): bool
    {
        return $flag === true || $flag === 'true';
    }

    /**
     * Verify Apple Sign-In JWT.
     *
     * @return array{id: string, email: ?string, first_name: ?string, last_name: ?string}
     */
    private function verifyApple(string $identityToken): array
    {
        $expectedClientId = config('services.apple.client_id');
        if (! is_string($expectedClientId) || $expectedClientId === '') {
            Log::error('Apple sign-in attempted without services.apple.client_id configured');
            throw new Error('Apple sign-in is not available right now.');
        }

        try {
            $jwks = $this->getAppleJwks();
            $keys = JWK::parseKeySet($jwks, 'RS256');

            $decoded = JWT::decode($identityToken, $keys);
            $payload = (array) $decoded;

            if (! isset($payload['sub'])) {
                throw new Error('Invalid Apple token payload.');
            }

            if (($payload['iss'] ?? '') !== 'https://appleid.apple.com') {
                throw new Error('Invalid Apple token issuer.');
            }

            if (($payload['aud'] ?? null) !== $expectedClientId) {
                throw new Error('Apple token audience mismatch.');
            }

            return [
                'id' => $payload['sub'],
                'email' => $this->isVerifiedFlag($payload['email_verified'] ?? null)
                    ? ($payload['email'] ?? null)
                    : null,
                'first_name' => null, // Apple only sends name on first auth
                'last_name' => null,
            ];
        } catch (Error $e) {
            throw $e;
        } catch (\Throwable $e) {
            Log::error('Apple auth verification failed', ['error' => $e->getMessage()]);
            throw new Error('Could not verify Apple credentials.');
        }
    }

    /**
     * Fetch Apple's JWKS (cached for 1 hour).
     *
     * @return array{keys: array}
     */
    private function getAppleJwks(): array
    {
        return Cache::remember('apple_jwks', 3600, function (): array {
            $response = Http::get('https://appleid.apple.com/auth/keys');

            if (! $response->successful()) {
                throw new Error('Failed to fetch Apple public keys.');
            }

            return $response->json();
        });
    }
}
