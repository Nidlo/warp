<?php

declare(strict_types=1);

use App\Filament\Pages\Operations\FitscanCeleryStatusPage;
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

it('grants Filament page access to super-admin and denies support', function (): void {
    $this->actingAs($this->admin);
    expect(FitscanCeleryStatusPage::canAccess())->toBeTrue();

    $this->actingAs($this->support);
    expect(FitscanCeleryStatusPage::canAccess())->toBeFalse();
});

it('returns the normalized live shape when fitscan responds 200', function (): void {
    Http::fake([
        'fitscan.test/api/v1/admin/celery/status' => Http::response([
            'workers' => [
                'count' => 2,
                'names' => ['celery@host-a', 'celery@host-b'],
                'reachable' => true,
            ],
            'queue' => ['name' => 'celery', 'depth' => 7],
            'active_tasks' => 3,
            'scheduled_tasks' => 1,
            'broker_reachable' => true,
            'checked_at' => '2026-05-07T10:30:00+00:00',
        ], 200),
    ]);

    $status = app(FitscanService::class)->celeryStatus();

    expect($status['reachable'])->toBeTrue();
    expect($status['workers_count'])->toBe(2);
    expect($status['workers_names'])->toBe(['celery@host-a', 'celery@host-b']);
    expect($status['queue_depth'])->toBe(7);
    expect($status['active_tasks'])->toBe(3);
    expect($status['scheduled_tasks'])->toBe(1);
    expect($status['broker_reachable'])->toBeTrue();
    expect($status['checked_at'])->toBe('2026-05-07T10:30:00+00:00');
    expect($status['error'])->toBeNull();
});

it('sends the X-Admin-API-Key header so fitscan can authenticate the request', function (): void {
    Http::fake([
        'fitscan.test/*' => Http::response(['workers' => ['count' => 0, 'names' => []], 'queue' => ['name' => 'celery', 'depth' => 0], 'active_tasks' => 0, 'scheduled_tasks' => 0, 'broker_reachable' => true, 'checked_at' => '2026-05-07T10:30:00+00:00'], 200),
    ]);

    app(FitscanService::class)->celeryStatus();

    Http::assertSent(function ($request) {
        return $request->hasHeader('X-Admin-API-Key', 'test-shared-secret');
    });
});

it('returns reachable=false with a sentinel-default shape when fitscan is down', function (): void {
    Http::fake([
        'fitscan.test/*' => Http::response('boom', 503),
    ]);

    $status = app(FitscanService::class)->celeryStatus();

    expect($status['reachable'])->toBeFalse();
    expect($status['workers_count'])->toBe(0);
    expect($status['workers_names'])->toBe([]);
    expect($status['queue_depth'])->toBeNull();
    expect($status['error'])->toContain('503');
});

it('returns reachable=false when the admin key is not configured', function (): void {
    config(['services.fitscan.admin_api_key' => null]);

    $status = app(FitscanService::class)->celeryStatus();

    expect($status['reachable'])->toBeFalse();
    expect($status['error'])->toContain('not configured');
});

it('returns reachable=false on a network exception (timeout, DNS, etc.)', function (): void {
    // Simulate a connection refused by faking a connection-level failure.
    Http::fake(function () {
        throw new \Illuminate\Http\Client\ConnectionException('connect timeout');
    });

    $status = app(FitscanService::class)->celeryStatus();

    expect($status['reachable'])->toBeFalse();
    // Match either the simulated message OR Guzzle's actual runtime
    // wording ("Connection refused", "Could not resolve host", etc.) -
    // we only care that SOME network-level error was surfaced, not the
    // exact phrasing the runtime happens to use this version of Guzzle.
    expect($status['error'])->toMatch('/connect timeout|connection refused|could not resolve|cURL error|unreachable/i');
});

it('builds summary stats that flag zero workers and show a dash for an unknown queue depth', function (): void {
    $page = new FitscanCeleryStatusPage;
    $base = ['active_tasks' => 3, 'scheduled_tasks' => 1, 'queue_depth' => null];

    $down = $page->getSummaryStats($base + ['workers_count' => 0]);
    $up = $page->getSummaryStats(['workers_count' => 2, 'active_tasks' => 3, 'scheduled_tasks' => 1, 'queue_depth' => 7]);

    expect($down)->toHaveCount(4)
        ->and($down[0]->getLabel())->toBe('Workers')
        ->and($down[0]->getColor())->toBe('danger')
        ->and($down[3]->getValue())->toBe('-')
        ->and($up[0]->getColor())->toBe('success')
        ->and($up[0]->getValue())->toBe('2')
        ->and($up[3]->getValue())->toBe('7');
});
