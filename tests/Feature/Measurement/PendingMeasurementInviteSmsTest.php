<?php

declare(strict_types=1);

use App\Events\PendingMeasurementCreated;
use App\Listeners\SendPendingMeasurementInviteSms;
use App\Models\Measurement;
use App\Services\Measurement\MeasurementService;
use App\Services\Sms\SmsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;

uses(RefreshDatabase::class);

beforeEach(function () {
    // The base phpunit.xml flips auto-invite to false so unrelated tests
    // don't accidentally fire SMS. Each test in this file opts in.
    config()->set('measurements.auto_invite_enabled', true);
    config()->set('measurements.invite_dedupe_hours', 24);
    config()->set('app.frontend_url', 'https://nidlo.test');
});

function park(string $phone = '+233241234567'): Measurement
{
    return app(MeasurementService::class)->createForPendingClient(
        pendingClientPhone: $phone,
        label: 'Walk-in',
        unit: 'cm',
        data: [
            'upper_body' => ['bust' => 91.4, 'waist' => 72.0],
            'lower_body' => ['hips' => 100.0],
            'vertical' => ['full_height' => 170.0],
        ],
    );
}

it('dispatches PendingMeasurementCreated after createForPendingClient commits', function () {
    Event::fake();

    $row = park();

    Event::assertDispatched(
        PendingMeasurementCreated::class,
        fn (PendingMeasurementCreated $e) => $e->measurement->id === $row->id,
    );
});

it('sends an SMS via SmsService and stamps pending_invite_sent_at', function () {
    $mock = $this->mock(SmsService::class);
    $mock->shouldReceive('send')
        ->once()
        ->withArgs(function (string $phone, string $message) {
            return $phone === '+233241234567'
                && str_contains($message, 'Nidlo')
                && str_contains($message, 'https://nidlo.test/auth/phone');
        })
        ->andReturn(true);

    $row = park();

    expect($row->refresh()->pending_invite_sent_at)->not->toBeNull();
});

it('deduplicates SMS per phone within the configured window', function () {
    $mock = $this->mock(SmsService::class);
    // Two parks for the same phone — only the FIRST should fire SMS.
    $mock->shouldReceive('send')->once()->andReturn(true);

    $first = park();
    $second = park();

    // Both rows still get the column stamped so the audit trail is honest.
    expect($first->refresh()->pending_invite_sent_at)->not->toBeNull();
    expect($second->refresh()->pending_invite_sent_at)->not->toBeNull();
    expect($second->id)->not->toBe($first->id);
});

it('sends SMS for distinct phones independently', function () {
    $mock = $this->mock(SmsService::class);
    $mock->shouldReceive('send')->twice()->andReturn(true);

    park(phone: '+233241111111');
    park(phone: '+233242222222');
});

it('skips SMS entirely when auto_invite_enabled is false', function () {
    config()->set('measurements.auto_invite_enabled', false);

    $mock = $this->mock(SmsService::class);
    $mock->shouldReceive('send')->never();

    $row = park();

    // Column is also untouched when the feature is off — there's nothing
    // to audit if no outreach happened.
    expect($row->refresh()->pending_invite_sent_at)->toBeNull();
});

it('does nothing on event with a null phone (defensive, should not happen)', function () {
    $mock = $this->mock(SmsService::class);
    $mock->shouldReceive('send')->never();

    $row = Measurement::factory()->create([
        'user_id' => null,
        'pending_client_phone' => null,
    ]);

    app(SendPendingMeasurementInviteSms::class)
        ->handle(new PendingMeasurementCreated($row));

    expect(true)->toBeTrue();
});
