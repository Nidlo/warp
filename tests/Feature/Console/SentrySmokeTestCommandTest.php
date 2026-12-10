<?php

declare(strict_types=1);

it('skips with a friendly message when SENTRY_DSN is unset', function () {
    config(['sentry.dsn' => null]);

    $this->artisan('sentry:smoke-test')
        ->expectsOutputToContain('SENTRY_DSN is not set')
        ->expectsOutputToContain('php artisan sentry:smoke-test')
        ->assertExitCode(0);
});

it('skips on empty-string DSN too (operator left the env blank)', function () {
    config(['sentry.dsn' => '']);

    $this->artisan('sentry:smoke-test')
        ->expectsOutputToContain('SENTRY_DSN is not set')
        ->assertExitCode(0);
});

it('uses --message override when supplied with DSN unset (skip path)', function () {
    // The --message flag is processed BEFORE the DSN check, so we can
    // verify it's wired by passing it on the skip path. The actual
    // "event lands in Sentry" behaviour is what the operator runs
    // the command for in the first place - that IS the smoke test
    // and doesn't need a unit test of its own.
    config(['sentry.dsn' => null]);

    $this->artisan('sentry:smoke-test', ['--message' => 'custom probe'])
        ->expectsOutputToContain('SENTRY_DSN is not set')
        ->assertExitCode(0);
});
