<?php

declare(strict_types=1);

use App\Services\Fitscan\FitscanService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

beforeEach(function (): void {
    config([
        'services.fitscan.url' => 'http://fitscan.test',
        'services.fitscan.admin_api_key' => 'test-shared-secret',
        'services.fitscan.timeout' => 5,
    ]);
});

it('buckets a connection failure into a friendly category on the usage probe', function (): void {
    // Audit fix (S-13 / B-LV-10) — the admin UI rendered $e->getMessage()
    // verbatim, leaking cURL paths + library versions + internal
    // hostnames. The bucketing helper replaces the raw text with a
    // stable category sentinel; the full exception still lands in the
    // structured log via Log::warning.
    Http::fake([
        'fitscan.test/*' => fn () => throw new ConnectionException(
            'cURL error 7: Failed to connect to fitscan.test port 80 after 0 ms: Connection refused'
        ),
    ]);

    $usage = app(FitscanService::class)->usage();

    expect($usage['reachable'])->toBeFalse();
    // Bucket — NOT the raw cURL message.
    expect($usage['error'])->toBe(
        'Connection refused — Fitscan is unreachable at the configured URL.'
    );
    expect($usage['error'])->not->toContain('cURL');
    expect($usage['error'])->not->toContain('port 80');
});

it('buckets a connection failure on the celeryStatus probe', function (): void {
    Http::fake([
        'fitscan.test/*' => fn () => throw new ConnectionException(
            'cURL error 7: Failed to connect'
        ),
    ]);

    $status = app(FitscanService::class)->celeryStatus();

    expect($status['reachable'])->toBeFalse();
    expect($status['error'])->toBe(
        'Connection refused — Fitscan is unreachable at the configured URL.'
    );
    expect($status['error'])->not->toContain('cURL');
});

it('keeps the existing HTTP-status branch shape for non-2xx responses', function (): void {
    // Non-network failures still surface "Fitscan returned HTTP NNN" —
    // that branch never went through getMessage() so it didn't need
    // bucketing. Pinning the existing shape so a later refactor can't
    // accidentally drop the status code.
    Http::fake([
        'fitscan.test/*' => Http::response('boom', 503),
    ]);

    $usage = app(FitscanService::class)->usage();

    expect($usage['reachable'])->toBeFalse();
    expect($usage['error'])->toContain('503');
});
