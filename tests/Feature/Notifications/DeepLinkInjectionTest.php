<?php

declare(strict_types=1);

use App\Enums\NotificationType;
use App\Models\User;
use App\Services\Notification\NotificationEmailComposer;
use App\Services\Notification\NotificationService;
use App\Services\Notification\ResendMailer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;

uses(RefreshDatabase::class);

/**
 * BE-NIDLO-NOTIF: deep-link URL injection across SMS + email.
 *
 * Confirms: the URL plumbing is sound across both delivery channels, so
 * a designer/client SMS or email always points the recipient at the
 * relevant page (order, payout, payment, dispute, etc.) instead of
 * leaving them with nothing actionable.
 *
 * The in-app notification feed keeps the RELATIVE path on the DB row
 * (frontend handles those fine). Absolutization only happens at the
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

    expect($sms)->toBe('Nidlo: Your code: 123456')
        ->and($sms)->not->toContain('View:');
});

it('preserves the URL when title+body would otherwise exceed 160 chars', function () {
    // 200-char body, must be truncated, but the URL line must survive.
    $longBody = str_repeat('the order is ready and waiting for review. ', 5);
    $url = 'https://nidlo.test/orders/0190abcd-3f4e-7000-a000-1234567890ab';

    $sms = NotificationService::composeSmsMessage('Order update', $longBody, $url);

    expect(mb_strlen($sms))->toBeLessThanOrEqual(160)
        ->and($sms)->toEndWith(" View: {$url}")
        ->and($sms)->toContain('...');  // truncation marker present
});

it('ends with the settings stop link and stays within one SMS', function () {
    $url = 'https://nidlo.test/n/0190abcd-3f4e-7000-a000-1234567890ab?c=sms&s=0123456789abcdef';

    $sms = NotificationService::composeSmsMessage('Order update', str_repeat('Your order moved on. ', 10), $url, 'https://api.nidlo.test/p');

    expect(mb_strlen($sms))->toBeLessThanOrEqual(160)
        ->and($sms)->toEndWith(" View: {$url} Stop: https://api.nidlo.test/p");
});

it('sends the sms stop link to the notification settings', function () {
    config(['app.frontend_url' => 'https://app.nidlo.test']);

    $this->get('/p')->assertRedirect('https://app.nidlo.test/notifications/preferences');
});

it('absolutizes the email href so mail clients can resolve it', function () {
    Event::fake();

    $user = User::factory()->client()->create(['email' => 'client@example.com']);

    $composer = app(NotificationEmailComposer::class);
    $mailer = Mockery::mock(ResendMailer::class);
    $mailer->allows('isConfigured')->andReturn(true);
    $mailer->shouldReceive('send')
        ->once()
        ->withArgs(function (string $toAddress, string $subject, string $html, string $unsubscribeUrl): bool {
            return $toAddress === 'client@example.com'
                && str_contains($html, 'href="https://nidlo.test/orders/abc-123"');
        });

    $service = notificationService(mailer: $mailer);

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
    $notification = notificationService()->send(
        $user,
        NotificationType::OrderCreated,
        'New order',
        'Body',
        [],
        '/orders/abc-123',
    );

    expect($notification->action_url)->toBe('/orders/abc-123');
});

it('routes a signed deep link into the FCM push click_action', function () {
    Event::fake();
    $sent = [];

    $user = User::factory()->client()->create(['fcm_token' => 'fcm-tok']);

    $notification = notificationService(fcm: recordingFcm($sent))->send(
        $user,
        NotificationType::OrderCreated,
        'New order',
        'Body',
        ['order_id' => 'abc-123'],
        '/orders/abc-123',
    );

    expect($sent[0]['data']['click_action'] ?? null)->toBe(\App\Services\Messaging\DeepLink::for($notification->id, 'push'));
});
