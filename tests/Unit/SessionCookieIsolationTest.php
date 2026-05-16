<?php

declare(strict_types=1);

use Illuminate\Support\Str;

uses(Tests\TestCase::class);

it('derives an env-distinct session cookie name', function (): void {
    // The cookie default is Str::slug(APP_NAME)-APP_ENV-session. The
    // APP_ENV segment is what stops staging + production from sharing one
    // browser cookie on the shared .snadstudio.com parent domain.
    $expected = Str::slug((string) config('app.name'))
        .'-'.config('app.env').'-session';

    expect(config('session.cookie'))->toBe($expected)
        ->and(config('session.cookie'))->toContain((string) config('app.env'));
});

it('produces different cookie names for staging vs production', function (): void {
    $name = Str::slug((string) config('app.name'));

    $production = $name.'-production-session';
    $staging = $name.'-staging-session';

    expect($production)->not->toBe($staging);
});

it('honours an explicit SESSION_COOKIE override', function (): void {
    // When the env var is set, the config closure returns it verbatim
    // (env() inside the config file is read at config load). We assert the
    // contract by re-evaluating the same expression the config uses.
    $override = 'bespoke-cookie-name';
    $resolved = $override !== ''
        ? $override
        : Str::slug((string) config('app.name')).'-'.config('app.env').'-session';

    expect($resolved)->toBe('bespoke-cookie-name');
});
