<?php

declare(strict_types=1);

use App\Services\Auth\SocialAuthService;
use GraphQL\Error\Error;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

beforeEach(function () {
    Cache::forget('apple_jwks');
    config()->set('services.google.client_id', 'good-client.apps.googleusercontent.com');
    config()->set('services.apple.client_id', 'com.nidlo.web');
});

// ─── Google audience / sub guards (BE-NIDLO-AUTH-16) ─────────────────────

it('rejects a Google id_token whose aud does not match the configured client_id', function () {
    config()->set('services.google.client_id', 'expected-client-id.apps.googleusercontent.com');

    Http::fake([
        'https://oauth2.googleapis.com/tokeninfo*' => Http::response([
            'aud' => 'attacker-client-id.apps.googleusercontent.com',
            'sub' => 'google-user-12345',
            'email' => 'attacker@example.com',
        ]),
    ]);

    expect(fn () => app(SocialAuthService::class)->verify('google', 'a.b.c'))
        ->toThrow(Error::class, 'Google token audience mismatch');
});

it('rejects a Google id_token with a missing `sub` claim', function () {
    Http::fake([
        'https://oauth2.googleapis.com/tokeninfo*' => Http::response([
            'aud' => 'good-client.apps.googleusercontent.com',
            'email' => 'kofi@example.com',
            // sub deliberately absent
        ]),
    ]);

    expect(fn () => app(SocialAuthService::class)->verify('google', 'a.b.c'))
        ->toThrow(Error::class, 'Invalid Google token payload');
});

it('rejects a Google access_token that tokeninfo rejects', function () {
    Http::fake([
        'https://oauth2.googleapis.com/tokeninfo*' => Http::response(['error' => 'invalid_token'], 400),
    ]);

    expect(fn () => app(SocialAuthService::class)->verify('google', 'opaque-access-token'))
        ->toThrow(Error::class, 'Invalid Google token');
});

it('accepts a valid Google id_token with matching aud and sub', function () {
    config()->set('services.google.client_id', 'good-client.apps.googleusercontent.com');

    Http::fake([
        'https://oauth2.googleapis.com/tokeninfo*' => Http::response([
            'aud' => 'good-client.apps.googleusercontent.com',
            'sub' => 'google-user-99999',
            'email' => 'kofi@example.com',
            'email_verified' => 'true',
            'given_name' => 'Kofi',
            'family_name' => 'Mensah',
        ]),
    ]);

    $result = app(SocialAuthService::class)->verify('google', 'a.b.c');

    expect($result['id'])->toBe('google-user-99999');
    expect($result['email'])->toBe('kofi@example.com');
    expect($result['first_name'])->toBe('Kofi');
    expect($result['last_name'])->toBe('Mensah');
});

// ─── Apple JWKS / signature failure paths ────────────────────────────────

it('returns a friendly error when Apple JWKS endpoint fails', function () {
    Http::fake([
        'https://appleid.apple.com/auth/keys' => Http::response('Service Unavailable', 503),
    ]);

    // The JWKS-fetch failure throws a GraphQL\Error\Error directly, which
    // is preserved by the catch-and-rethrow ladder - so the user sees the
    // specific "Failed to fetch Apple public keys" message rather than the
    // generic verification-failed wrapper.
    expect(fn () => app(SocialAuthService::class)->verify('apple', 'a.b.c'))
        ->toThrow(Error::class, 'Failed to fetch Apple public keys');
});

it('returns a friendly error when Apple signing keys are empty / malformed', function () {
    // JWKS returns a syntactically valid but empty key set. JWT::decode
    // will throw because no key matches - the wrapper converts it to a
    // user-friendly error rather than leaking the JWT exception.
    Http::fake([
        'https://appleid.apple.com/auth/keys' => Http::response(['keys' => []]),
    ]);

    expect(fn () => app(SocialAuthService::class)->verify('apple', 'a.b.c'))
        ->toThrow(Error::class, 'Could not verify Apple credentials');
});

it('returns a friendly error when Apple identity token is malformed (replay of garbage)', function () {
    // Valid JWKS but the supplied token isn't a JWT at all - exercises
    // the JWT::decode catch-all so we know an attacker replaying random
    // bytes gets rejected cleanly.
    Http::fake([
        'https://appleid.apple.com/auth/keys' => Http::response([
            'keys' => [
                [
                    'kty' => 'RSA',
                    'kid' => 'fake-kid',
                    'use' => 'sig',
                    'alg' => 'RS256',
                    'n' => 'sXch8avkX',
                    'e' => 'AQAB',
                ],
            ],
        ]),
    ]);

    expect(fn () => app(SocialAuthService::class)->verify('apple', 'not-a-jwt'))
        ->toThrow(Error::class, 'Could not verify Apple credentials');
});

it('rejects unsupported provider name early', function () {
    expect(fn () => app(SocialAuthService::class)->verify('facebook', 'token'))
        ->toThrow(Error::class, 'Unsupported provider');
});

// ─── Token audience and verified email ───────────────────────────────────

it('rejects a Google access token issued to another app', function () {
    Http::fake([
        'https://oauth2.googleapis.com/tokeninfo*' => Http::response([
            'aud' => 'some-other-app.apps.googleusercontent.com',
            'azp' => 'some-other-app.apps.googleusercontent.com',
            'sub' => 'google-user-1',
            'email' => 'victim@example.com',
            'email_verified' => 'true',
        ]),
    ]);

    expect(fn () => app(SocialAuthService::class)->verify('google', 'opaque-access-token'))
        ->toThrow(Error::class, 'Google token audience mismatch');
});

it('accepts a Google access token issued to Nidlo and fetches the name', function () {
    Http::fake([
        'https://oauth2.googleapis.com/tokeninfo*' => Http::response([
            'aud' => 'good-client.apps.googleusercontent.com',
            'sub' => 'google-user-2',
            'email' => 'ama@example.com',
            'email_verified' => 'true',
        ]),
        'https://www.googleapis.com/oauth2/v3/userinfo*' => Http::response([
            'given_name' => 'Ama',
            'family_name' => 'Owusu',
        ]),
    ]);

    $result = app(SocialAuthService::class)->verify('google', 'opaque-access-token');

    expect($result['id'])->toBe('google-user-2')
        ->and($result['email'])->toBe('ama@example.com')
        ->and($result['first_name'])->toBe('Ama');
});

it('drops an email Google has not verified', function () {
    Http::fake([
        'https://oauth2.googleapis.com/tokeninfo*' => Http::response([
            'aud' => 'good-client.apps.googleusercontent.com',
            'sub' => 'google-user-3',
            'email' => 'unverified@example.com',
            'email_verified' => 'false',
            'given_name' => 'Yaw',
        ]),
    ]);

    expect(app(SocialAuthService::class)->verify('google', 'a.b.c')['email'])->toBeNull();
});

it('refuses Google sign-in when no client id is configured', function () {
    config()->set('services.google.client_id', null);
    Http::fake();

    expect(fn () => app(SocialAuthService::class)->verify('google', 'a.b.c'))
        ->toThrow(Error::class, 'Google sign-in is not available');
    Http::assertNothingSent();
});

it('refuses Apple sign-in when no client id is configured', function () {
    config()->set('services.apple.client_id', '');
    Http::fake();

    expect(fn () => app(SocialAuthService::class)->verify('apple', 'a.b.c'))
        ->toThrow(Error::class, 'Apple sign-in is not available');
});
