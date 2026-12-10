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
        return match ($provider) {
            'google' => $this->verifyGoogle($token),
            'apple' => $this->verifyApple($token),
            default => throw new Error("Unsupported provider: {$provider}"),
        };
    }

    /**
     * Verify Google token (access_token or id_token).
     *
     * @return array{id: string, email: ?string, first_name: ?string, last_name: ?string}
     */
    private function verifyGoogle(string $token): array
    {
        try {
            // Determine token type: JWTs (id_tokens) contain dots, access_tokens don't
            $isIdToken = substr_count($token, '.') === 2;

            if ($isIdToken) {
                $response = Http::get('https://oauth2.googleapis.com/tokeninfo', [
                    'id_token' => $token,
                ]);
            } else {
                // Access token - use userinfo endpoint
                $response = Http::withToken($token)
                    ->get('https://www.googleapis.com/oauth2/v3/userinfo');
            }

            if (! $response->successful()) {
                throw new Error('Invalid Google token.');
            }

            $data = $response->json();

            // Audience check only applies to id_tokens
            if ($isIdToken) {
                $expectedClientId = config('services.google.client_id');
                if ($expectedClientId && ($data['aud'] ?? null) !== $expectedClientId) {
                    throw new Error('Google token audience mismatch.');
                }
            }

            // `sub` is the canonical Google user id - refuse to mint a Nidlo
            // account if it's missing rather than letting `null` propagate
            // and become an empty `google_id`. (BE-NIDLO-AUTH-16)
            if (! isset($data['sub']) || $data['sub'] === '') {
                throw new Error('Invalid Google token payload.');
            }

            // Google provides given_name/family_name; fall back to splitting name
            $firstName = $data['given_name'] ?? null;
            $lastName = $data['family_name'] ?? null;

            if ($firstName === null && isset($data['name'])) {
                $parts = explode(' ', $data['name'], 2);
                $firstName = $parts[0];
                $lastName = $parts[1] ?? null;
            }

            return [
                'id' => (string) $data['sub'],
                'email' => $data['email'] ?? null,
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
     * Verify Apple Sign-In JWT.
     *
     * @return array{id: string, email: ?string, first_name: ?string, last_name: ?string}
     */
    private function verifyApple(string $identityToken): array
    {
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

            $expectedClientId = config('services.apple.client_id');
            if ($expectedClientId && ($payload['aud'] ?? null) !== $expectedClientId) {
                throw new Error('Apple token audience mismatch.');
            }

            return [
                'id' => $payload['sub'],
                'email' => $payload['email'] ?? null,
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
