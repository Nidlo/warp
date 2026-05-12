<?php

declare(strict_types=1);

use App\Enums\NotificationType;
use App\Models\User;
use App\Services\Notification\NotificationEmailComposer;
use App\Services\Notification\NotificationService;
use App\Services\Notification\ResendMailer;
use App\Services\Sms\SmsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;

uses(RefreshDatabase::class);

/**
 * BE-NIDLO-NOTIF — deep-link URL injection across SMS + email.
 *
 * Confirms: the URL plumbing is sound across both delivery channels, so
 * a designer/client SMS or email always points the recipient at the
 * relevant page (order, payout, payment, dispute, etc.) instead of
 * leaving them with nothing actionable.
 *
 * The in-app notification feed keeps the RELATIVE path on the DB row
 * (frontend handles those fine) — absolutization only happens at the
 * outbound-channel boundary.
 */
beforeEach(function () {
    config(['app.frontend_url' => 'https://nidlo.test']);
});

it('absolutizes a bare path against config(app.frontend_url)', function () {
    expect(NotificationService::absolutizeUrl('/orders/abc-123'))
        ->toBe('https://nidlo.test/orders/abc-123');
});

it('leaves an already-absolute https URL untouched', function () {
    expect(NotificationService::absolutizeUrl('https://other.example/orders/x'))
        ->toBe('https://other.example/orders/x');
});

it('returns null for null or empty actionUrl', function () {
    expect(NotificationService::absolutizeUrl(null))->toBeNull()
        ->and(NotificationService::absolutizeUrl(''))->toBeNull();
});

it('handles a trailing-slash base + a path without leading slash gracefully', function () {
    config(['app.frontend_url' => 'https://nidlo.test/']);
    expect(NotificationService::absolutizeUrl('orders/abc'))
        ->toBe('https://nidlo.test/orders/abc');
});

it('falls back to app.url when frontend_url is unset', function () {
    config(['app.frontend_url' => null, 'app.url' => 'https://fallback.test']);
    expect(NotificationService::absolutizeUrl('/orders/abc'))
        ->toBe('https://fallback.test/orders/abc');
});

it('builds an SMS body that contains the absolute deep-link URL', function () {
    $sms = NotificationService::composeSmsMessage(
        'New order',
        'Ama just commissioned a Kaba & Slit.',
        'https://nidlo.test/orders/abc-123',
    );

    expect($sms)->toStartWith('Nidlo: ')
        ->and($sms)->toContain('Ama just commissioned')
        ->and($sms)->toEndWith(' View: https://nidlo.test/orders/abc-123');
});

it('omits the URL line cleanly when actionUrl is null (OTP-style messages)', function () {
    $sms = NotificationService::composeSmsMessage('Your code', '123456', null);

    expect($sms)->toBe('Nidlo: Your code — 123456')
        ->and($sms)->not->toContain('View:');
});

it('preserves the URL when title+body would otherwise exceed 160 chars', function () {
    // 200-char body — must be truncated, but the URL line must survive.
    $longBody = str_repeat('the order is ready and waiting for review. ', 5);
    $url = 'https://nidlo.test/orders/0190abcd-3f4e-7000-a000-1234567890ab';

    $sms = NotificationService::composeSmsMessage('Order update', $longBody, $url);

    expect(mb_strlen($sms))->toBeLessThanOrEqual(160)
        ->and($sms)->toEndWith(" View: {$url}")
        ->and($sms)->toContain('...');  // truncation marker present
});

it('absolutizes the email href so mail clients can resolve it', function () {
    Event::fake();

    $user = User::factory()->client()->create(['email' => 'client@example.com']);

    $composer = app(NotificationEmailComposer::class);
    $mailer = Mockery::mock(ResendMailer::class);
    $mailer->shouldReceive('send')
        ->once()
        ->withArgs(function (string $toAddress, string $subject, string $html, string $unsubscribeUrl): bool {
            return $toAddress === 'client@example.com'
                && str_contains($html, 'href="https://nidlo.test/orders/abc-123"');
        });

    $service = new NotificationService(
        Mockery::mock(SmsService::class)->shouldIgnoreMissing(),
        $mailer,
        $composer,
    );

    $service->send(
        $user,
        NotificationType::OrderCreated,
        'New order',
        'Ama just commissioned a piece.',
        ['order_id' => 'abc-123'],
        '/orders/abc-123',
    );
});

it('still stores the RELATIVE path on the notification row (in-app feed compat)', function () {
    Event::fake();

    $user = User::factory()->client()->create();
    $service = new NotificationService(
        Mockery::mock(SmsService::class)->shouldIgnoreMissing(),
        Mockery::mock(ResendMailer::class)->shouldIgnoreMissing(),
        app(NotificationEmailComposer::class),
    );

    $notification = $service->send(
        $user,
        NotificationType::OrderCreated,
        'New order',
        'Body',
        [],
        '/orders/abc-123',
    );

    expect($notification->action_url)->toBe('/orders/abc-123');
});

it('routes the absolute URL into the FCM push click_action', function () {
    Event::fake();
    \Illuminate\Support\Facades\Queue::fake();

    $user = User::factory()->client()->create(['fcm_token' => 'fcm-tok']);
    $service = new NotificationService(
        Mockery::mock(SmsService::class)->shouldIgnoreMissing(),
        Mockery::mock(ResendMailer::class)->shouldIgnoreMissing(),
        app(NotificationEmailComposer::class),
    );

    $service->send(
        $user,
        NotificationType::OrderCreated,
        'New order',
        'Body',
        ['order_id' => 'abc-123'],
        '/orders/abc-123',
    );

    \Illuminate\Support\Facades\Queue::assertPushed(
        \App\Jobs\SendPushNotification::class,
        fn ($job): bool => ($job->data['click_action'] ?? null) === 'https://nidlo.test/orders/abc-123',
    );
});
