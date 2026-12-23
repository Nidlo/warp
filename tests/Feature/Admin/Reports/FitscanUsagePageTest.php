<?php

declare(strict_types=1);

use App\Filament\Pages\Reports\FitscanUsagePage;
use App\Models\User;
use App\Services\Fitscan\FitscanService;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Role::firstOrCreate(['name' => 'super-admin', 'guard_name' => 'web']);
    Role::firstOrCreate(['name' => 'support', 'guard_name' => 'web']);

    $this->admin = User::factory()->create();
    $this->admin->assignRole('super-admin');

    $this->support = User::factory()->create();
    $this->support->assignRole('support');

    config([
        'services.fitscan.url' => 'http://fitscan.test',
        'services.fitscan.admin_api_key' => 'test-shared-secret',
        'services.fitscan.timeout' => 5,
    ]);

    Filament::setCurrentPanel(Filament::getPanel('admin'));
});

it('grants access to super-admin and denies support', function (): void {
    $this->actingAs($this->admin);
    expect(FitscanUsagePage::canAccess())->toBeTrue();

    $this->actingAs($this->support);
    expect(FitscanUsagePage::canAccess())->toBeFalse();
});

it('parses the usage payload into the normalized shape', function (): void {
    Http::fake([
        'fitscan.test/api/v1/admin/usage*' => Http::response([
            'from' => '2026-04-07T00:00:00+00:00',
            'until' => '2026-05-07T00:00:00+00:00',
            'total_measurements' => 50,
            'successful_measurements' => 45,
            'error_rate' => 0.1,
            'avg_latency_ms' => 1200,
            'p95_latency_ms' => 4500,
            'by_day' => [
                ['day' => '2026-05-06', 'total' => 10, 'succeeded' => 9, 'failed' => 1],
            ],
            'by_error_kind' => [
                ['error_kind' => 'pipeline', 'count' => 4],
                ['error_kind' => 'validation', 'count' => 1],
            ],
        ], 200),
    ]);

    $usage = app(FitscanService::class)->usage(30);

    expect($usage['reachable'])->toBeTrue();
    expect($usage['total_measurements'])->toBe(50);
    expect($usage['successful_measurements'])->toBe(45);
    expect($usage['error_rate'])->toBe(0.1);
    expect($usage['avg_latency_ms'])->toBe(1200);
    expect($usage['p95_latency_ms'])->toBe(4500);
    expect($usage['by_day'])->toHaveCount(1);
    expect($usage['by_error_kind'])->toHaveCount(2);
});

it('passes the days query parameter through to fitscan', function (): void {
    Http::fake([
        'fitscan.test/*' => Http::response([
            'from' => 'x', 'until' => 'y',
            'total_measurements' => 0, 'successful_measurements' => 0,
            'error_rate' => 0, 'avg_latency_ms' => null, 'p95_latency_ms' => null,
            'by_day' => [], 'by_error_kind' => [],
        ], 200),
    ]);

    app(FitscanService::class)->usage(7);

    Http::assertSent(fn ($req) => str_contains($req->url(), 'days=7'));
});

it('clamps days to the safe 1..365 window before forwarding', function (): void {
    Http::fake([
        'fitscan.test/*' => Http::response([
            'from' => 'x', 'until' => 'y',
            'total_measurements' => 0, 'successful_measurements' => 0,
            'error_rate' => 0, 'avg_latency_ms' => null, 'p95_latency_ms' => null,
            'by_day' => [], 'by_error_kind' => [],
        ], 200),
    ]);

    app(FitscanService::class)->usage(99999);
    Http::assertSent(fn ($req) => str_contains($req->url(), 'days=365'));

    app(FitscanService::class)->usage(0);
    Http::assertSent(fn ($req) => str_contains($req->url(), 'days=1'));
});

it('returns reachable=false sentinel shape when fitscan errors', function (): void {
    Http::fake([
        'fitscan.test/*' => Http::response('boom', 503),
    ]);

    $usage = app(FitscanService::class)->usage();

    expect($usage['reachable'])->toBeFalse();
    expect($usage['total_measurements'])->toBe(0);
    expect($usage['avg_latency_ms'])->toBeNull();
    expect($usage['by_day'])->toBe([]);
    expect($usage['error'])->toContain('503');
});

it('builds the summary cards and flags a high error rate in danger', function (): void {
    $usage = [
        'total_measurements' => 1200,
        'successful_measurements' => 1104,
        'error_rate' => 0.08,
        'avg_latency_ms' => 1500,
        'p95_latency_ms' => null,
    ];

    $stats = (new FitscanUsagePage)->getSummaryStats($usage);

    expect($stats)->toHaveCount(5);
    expect($stats[0]->getValue())->toBe('1,200');
    expect($stats[2]->getValue())->toBe('8.0%');
    expect($stats[2]->getColor())->toBe('danger');
    expect($stats[3]->getValue())->toBe('1,500 ms');
    expect($stats[4]->getValue())->toBe('-');

    $healthy = (new FitscanUsagePage)->getSummaryStats([...$usage, 'error_rate' => 0.01]);
    expect($healthy[2]->getColor())->toBe('success');
});
