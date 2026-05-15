<?php

declare(strict_types=1);

use App\Models\Measurement;
use App\Models\User;
use App\Services\Measurement\MeasurementService;
use App\Services\Sms\SmsService;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    config()->set('measurements.auto_invite_enabled', true);
    config()->set('measurements.orphan_retention_days', 90);
    config()->set('measurements.reminder_lead_days', 15);
    config()->set('app.frontend_url', 'https://nidlo.test');
});

function parkOlderThan(int $daysAgo, string $phone = '+233241234567'): Measurement
{
    // Park via the service so the listener+SMS pipeline is exercised, but
    // each test re-mocks SmsService so the park-time SMS goes nowhere.
    $row = app(MeasurementService::class)->createForPendingClient(
        pendingClientPhone: $phone,
        label: 'Walk-in',
        unit: 'cm',
        data: [
            'upper_body' => ['bust' => 91.4, 'waist' => 72.0],
            'lower_body' => ['hips' => 100.0],
            'vertical' => ['full_height' => 170.0],
        ],
    );
    Measurement::where('id', $row->id)
        ->update(['created_at' => now()->subDays($daysAgo)]);

    return $row->refresh();
}

it('reminds phones whose pending measurements fall inside the reminder window', function () {
    $mock = $this->mock(SmsService::class);
    // Park-time SMS for the row (auto-invite) + day-75 reminder = 2 sends.
    $mock->shouldReceive('send')
        ->twice()
        ->andReturn(true);

    $row = parkOlderThan(daysAgo: 80);

    $this->artisan('measurements:remind-pending-orphans')
        ->expectsOutputToContain('Reminded 1 phone')
        ->assertSuccessful();

    expect($row->refresh()->pending_reminder_sent_at)->not->toBeNull();
});

it('skips phones outside the reminder window (too young)', function () {
    $mock = $this->mock(SmsService::class);
    // Park-time SMS but no reminder.
    $mock->shouldReceive('send')->once()->andReturn(true);

    $row = parkOlderThan(daysAgo: 30);

    $this->artisan('measurements:remind-pending-orphans')
        ->expectsOutputToContain('No pending orphan measurements')
        ->assertSuccessful();

    expect($row->refresh()->pending_reminder_sent_at)->toBeNull();
});

it('skips phones already past the retention cutoff (the reaper handles them)', function () {
    $mock = $this->mock(SmsService::class);
    $mock->shouldReceive('send')->once()->andReturn(true);

    $row = parkOlderThan(daysAgo: 100);

    $this->artisan('measurements:remind-pending-orphans')
        ->expectsOutputToContain('No pending orphan measurements')
        ->assertSuccessful();

    expect($row->refresh()->pending_reminder_sent_at)->toBeNull();
});

it('only sends one SMS per phone even with multiple parked measurements', function () {
    $mock = $this->mock(SmsService::class);
    // 2 park-time SMS attempts (second deduped, but still goes through send call once)
    // Actually: first park sends, second is deduped by listener -> 1 park-time call.
    // Plus 1 reminder = 2 total.
    $mock->shouldReceive('send')->twice()->andReturn(true);

    $first = parkOlderThan(daysAgo: 80);
    $second = parkOlderThan(daysAgo: 78); // same phone

    $this->artisan('measurements:remind-pending-orphans')
        ->expectsOutputToContain('Reminded 1 phone')
        ->assertSuccessful();

    // BOTH rows get the column stamped so future runs skip the phone.
    expect($first->refresh()->pending_reminder_sent_at)->not->toBeNull();
    expect($second->refresh()->pending_reminder_sent_at)->not->toBeNull();
});

it('does not re-remind a phone that was already reminded', function () {
    $mock = $this->mock(SmsService::class);
    $mock->shouldReceive('send')->once()->andReturn(true); // park-time only

    $row = parkOlderThan(daysAgo: 80);
    $row->update(['pending_reminder_sent_at' => now()->subDay()]);

    $this->artisan('measurements:remind-pending-orphans')
        ->expectsOutputToContain('No pending orphan measurements')
        ->assertSuccessful();
});

it('ignores owned (claimed) measurements', function () {
    $mock = $this->mock(SmsService::class);
    $mock->shouldReceive('send')->never();

    $client = User::factory()->client()->create();
    $owned = Measurement::factory()->create(['user_id' => $client->id]);
    Measurement::where('id', $owned->id)->update(['created_at' => now()->subDays(80)]);

    $this->artisan('measurements:remind-pending-orphans')
        ->expectsOutputToContain('No pending orphan measurements')
        ->assertSuccessful();
});

it('dry-run reports phone count without sending', function () {
    $mock = $this->mock(SmsService::class);
    // Only park-time SMS - dry-run skips the reminder send.
    $mock->shouldReceive('send')->once()->andReturn(true);

    $row = parkOlderThan(daysAgo: 80);

    $this->artisan('measurements:remind-pending-orphans', ['--dry-run' => true])
        ->expectsOutputToContain('[dry-run] Would remind 1 phone')
        ->assertSuccessful();

    expect($row->refresh()->pending_reminder_sent_at)->toBeNull();
});

it('honours the --lead override', function () {
    $mock = $this->mock(SmsService::class);
    $mock->shouldReceive('send')->twice()->andReturn(true);

    // 60 days old, default lead=15 won't catch it (window is 75-90)
    // but lead=40 widens to 50-90.
    $row = parkOlderThan(daysAgo: 60);

    $this->artisan('measurements:remind-pending-orphans')
        ->expectsOutputToContain('No pending orphan measurements')
        ->assertSuccessful();
    expect($row->refresh()->pending_reminder_sent_at)->toBeNull();

    $this->artisan('measurements:remind-pending-orphans', ['--lead' => 40])
        ->expectsOutputToContain('Reminded 1 phone')
        ->assertSuccessful();
    expect($row->refresh()->pending_reminder_sent_at)->not->toBeNull();
});

it('rejects a lead larger than the retention window', function () {
    $this->artisan('measurements:remind-pending-orphans', ['--lead' => 100])
        ->expectsOutputToContain('must be less than retention window')
        ->assertExitCode(2);
});

it('bows out when outreach is disabled wholesale', function () {
    config()->set('measurements.auto_invite_enabled', false);

    $mock = $this->mock(SmsService::class);
    $mock->shouldReceive('send')->never();

    $this->artisan('measurements:remind-pending-orphans')
        ->expectsOutputToContain('Outreach disabled')
        ->assertSuccessful();
});
