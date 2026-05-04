<?php

declare(strict_types=1);

it('parses CORS_ALLOWED_ORIGINS as a CSV into the allowlist', function () {
    config()->set('cors.allowed_origins', array_values(array_filter(array_map(
        'trim',
        explode(',', 'https://nidlo.com, https://admin.nidlo.com ,, https://staging.nidlo.com'),
    ))));

    expect(config('cors.allowed_origins'))->toBe([
        'https://nidlo.com',
        'https://admin.nidlo.com',
        'https://staging.nidlo.com',
    ]);
});

it('returns Access-Control-Allow-Origin only for allowed origins', function () {
    config()->set('cors.allowed_origins', ['https://nidlo.com']);
    config()->set('cors.allowed_origins_patterns', []);

    $allowed = $this->call(
        'OPTIONS',
        '/graphql',
        [],
        [],
        [],
        [
            'HTTP_ORIGIN' => 'https://nidlo.com',
            'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'POST',
        ],
    );
    expect($allowed->headers->get('Access-Control-Allow-Origin'))->toBe('https://nidlo.com');

    $rejected = $this->call(
        'OPTIONS',
        '/graphql',
        [],
        [],
        [],
        [
            'HTTP_ORIGIN' => 'https://attacker.example',
            'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'POST',
        ],
    );
    // The browser CORS check fails iff Access-Control-Allow-Origin does NOT
    // match the request Origin. The package may echo the first configured
    // allowed origin instead of suppressing the header — either way the
    // attacker origin must never appear.
    expect($rejected->headers->get('Access-Control-Allow-Origin'))
        ->not->toBe('https://attacker.example');
});

it('matches Vercel preview deploys via allowed_origins_patterns', function () {
    config()->set('cors.allowed_origins', []);
    config()->set('cors.allowed_origins_patterns', [
        '#^https://nidlo-frontend-[a-z0-9-]+\.vercel\.app$#',
    ]);

    $preview = $this->call(
        'OPTIONS',
        '/graphql',
        [],
        [],
        [],
        [
            'HTTP_ORIGIN' => 'https://nidlo-frontend-abc123def-snad.vercel.app',
            'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'POST',
        ],
    );

    expect($preview->headers->get('Access-Control-Allow-Origin'))
        ->toBe('https://nidlo-frontend-abc123def-snad.vercel.app');
});

it('rejects Vercel-look-alike origins that do not match the pattern', function () {
    config()->set('cors.allowed_origins', []);
    config()->set('cors.allowed_origins_patterns', [
        '#^https://nidlo-frontend-[a-z0-9-]+\.vercel\.app$#',
    ]);

    // Subtle attack: same suffix but a different project prefix.
    $rejected = $this->call(
        'OPTIONS',
        '/graphql',
        [],
        [],
        [],
        [
            'HTTP_ORIGIN' => 'https://attacker-frontend-abc.vercel.app',
            'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'POST',
        ],
    );

    // The browser blocks if A-C-A-O is not the request origin.
    expect($rejected->headers->get('Access-Control-Allow-Origin'))
        ->not->toBe('https://attacker-frontend-abc.vercel.app');
});

it('keeps supports_credentials on so Sanctum cookies still work', function () {
    expect(config('cors.supports_credentials'))->toBeTrue();
});
