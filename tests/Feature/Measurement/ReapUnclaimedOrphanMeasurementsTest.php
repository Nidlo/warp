<?php

declare(strict_types=1);

use App\Models\Measurement;
use App\Models\User;
use App\Services\Measurement\MeasurementService;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function makeOrphan(int $daysAgo, string $phone = '+233241234567'): Measurement
{
    $service = app(MeasurementService::class);
    $row = $service->createForPendingClient(
        pendingClientPhone: $phone,
        label: 'Walk-in',
        unit: 'cm',
        data: [
            'upper_body' => ['bust' => 91.4, 'waist' => 72.0],
            'lower_body' => ['hips' => 100.0],
            'vertical' => ['full_height' => 170.0],
        ],
    );
    // Backdate created_at - fake() doesn't reach into the DB so we
    // update directly without triggering observers.
    Measurement::where('id', $row->id)
        ->update(['created_at' => now()->subDays($daysAgo)]);

    return $row->refresh();
}

it('reaps orphan measurements older than the configured retention window', function () {
    config()->set('measurements.orphan_retention_days', 90);
    $old = makeOrphan(daysAgo: 100);
    $recent = makeOrphan(daysAgo: 30, phone: '+233242222222');

    $exitCode = $this->artisan('measurements:reap-unclaimed-orphans')
        ->expectsOutputToContain('Reaped 1 unclaimed orphan measurement')
        ->run();

    expect($exitCode)->toBe(0);
    // Old orphan soft-deleted; the row itself stays (audit trail) but
    // deleted_at is set and the PII columns are wiped.
    expect(Measurement::withTrashed()->find($old->id)->deleted_at)->not->toBeNull();
    expect(Measurement::withTrashed()->find($old->id)->label)->toBe('[deleted]');
    // Recent orphan untouched.
    expect(Measurement::find($recent->id)?->deleted_at)->toBeNull();
});

it('ignores owned measurements regardless of age', function () {
    config()->set('measurements.orphan_retention_days', 90);
    $client = User::factory()->client()->create();
    $owned = Measurement::factory()->create(['user_id' => $client->id]);
    Measurement::where('id', $owned->id)->update(['created_at' => now()->subDays(365)]);

    $this->artisan('measurements:reap-unclaimed-orphans')
        ->expectsOutputToContain('No unclaimed orphan measurements')
        ->assertSuccessful();

    expect(Measurement::find($owned->id))->not->toBeNull();
    expect(Measurement::find($owned->id)->deleted_at)->toBeNull();
});

it('honours the --days override and reaps a younger orphan than the default would catch', function () {
    config()->set('measurements.orphan_retention_days', 90);
    $thirtyDayOldOrphan = makeOrphan(daysAgo: 45);

    // Default (90d) leaves it alone.
    $this->artisan('measurements:reap-unclaimed-orphans')
        ->expectsOutputToContain('No unclaimed orphan')
        ->assertSuccessful();
    expect(Measurement::find($thirtyDayOldOrphan->id)?->deleted_at)->toBeNull();

    // Tighter window (30d) reaps it.
    $this->artisan('measurements:reap-unclaimed-orphans', ['--days' => 30])
        ->expectsOutputToContain('Reaped 1 unclaimed orphan')
        ->assertSuccessful();
    expect(Measurement::withTrashed()->find($thirtyDayOldOrphan->id)->deleted_at)->not->toBeNull();
});

it('dry-run reports the count without deleting', function () {
    config()->set('measurements.orphan_retention_days', 90);
    $orphan = makeOrphan(daysAgo: 100);

    $this->artisan('measurements:reap-unclaimed-orphans', ['--dry-run' => true])
        ->expectsOutputToContain('[dry-run] Would reap 1')
        ->assertSuccessful();

    expect(Measurement::find($orphan->id)?->deleted_at)->toBeNull();
});

it('rejects an invalid retention window', function () {
    $this->artisan('measurements:reap-unclaimed-orphans', ['--days' => 0])
        ->expectsOutputToContain('Retention window must be at least 1 day.')
        ->assertExitCode(2);
});
