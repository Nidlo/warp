<?php

declare(strict_types=1);

use App\Models\Measurement;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function makeTrashed(int $daysAgo, ?User $user = null): Measurement
{
    $owner = $user ?? User::factory()->client()->create();
    $row = Measurement::factory()->create(['user_id' => $owner->id]);
    $row->delete();
    // Backdate deleted_at directly so we don't tangle with observers.
    Measurement::withTrashed()
        ->where('id', $row->id)
        ->update(['deleted_at' => now()->subDays($daysAgo)]);

    return $row->refresh();
}

it('hard-deletes soft-deleted measurements past the configured window', function () {
    config()->set('measurements.hard_delete_after_days', 90);
    $old = makeTrashed(daysAgo: 100);
    $recent = makeTrashed(daysAgo: 30);

    $exitCode = $this->artisan('measurements:purge-soft-deleted')
        ->expectsOutputToContain('Hard-deleted 1 measurement')
        ->run();

    expect($exitCode)->toBe(0);
    expect(Measurement::withTrashed()->find($old->id))->toBeNull();
    expect(Measurement::withTrashed()->find($recent->id))->not->toBeNull();
});

it('ignores active (non-soft-deleted) measurements regardless of age', function () {
    config()->set('measurements.hard_delete_after_days', 90);
    $client = User::factory()->client()->create();
    $active = Measurement::factory()->create(['user_id' => $client->id]);
    // Pretend the row has been around forever — still not soft-deleted, so
    // the purger must leave it alone.
    Measurement::where('id', $active->id)->update(['created_at' => now()->subDays(365)]);

    $this->artisan('measurements:purge-soft-deleted')
        ->expectsOutputToContain('No soft-deleted measurements')
        ->assertSuccessful();

    expect(Measurement::find($active->id))->not->toBeNull();
});

it('honours the --days override', function () {
    config()->set('measurements.hard_delete_after_days', 90);
    $row = makeTrashed(daysAgo: 45);

    // Default leaves it alone.
    $this->artisan('measurements:purge-soft-deleted')
        ->expectsOutputToContain('No soft-deleted measurements')
        ->assertSuccessful();
    expect(Measurement::withTrashed()->find($row->id))->not->toBeNull();

    // Tighter window purges it.
    $this->artisan('measurements:purge-soft-deleted', ['--days' => 30])
        ->expectsOutputToContain('Hard-deleted 1 measurement')
        ->assertSuccessful();
    expect(Measurement::withTrashed()->find($row->id))->toBeNull();
});

it('dry-run reports the count without deleting', function () {
    config()->set('measurements.hard_delete_after_days', 90);
    $row = makeTrashed(daysAgo: 100);

    $this->artisan('measurements:purge-soft-deleted', ['--dry-run' => true])
        ->expectsOutputToContain('[dry-run] Would hard-delete 1')
        ->assertSuccessful();

    expect(Measurement::withTrashed()->find($row->id))->not->toBeNull();
});

it('rejects an invalid window', function () {
    $this->artisan('measurements:purge-soft-deleted', ['--days' => 0])
        ->expectsOutputToContain('Purge window must be at least 1 day.')
        ->assertExitCode(2);
});
