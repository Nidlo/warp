<?php

declare(strict_types=1);

use App\Enums\NotificationType;
use App\Jobs\SendPushNotification;
use App\Models\Notification;
use App\Models\User;
use App\Services\Notification\NotificationEmailComposer;
use App\Services\Notification\NotificationService;
use App\Services\Notification\ResendMailer;
use App\Services\Sms\SmsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;

uses(RefreshDatabase::class);

function createNotificationService(?SmsService $sms = null): NotificationService
{
    $sms ??= Mockery::mock(SmsService::class)->shouldIgnoreMissing();
    // BE-NIDLO-NOTIF-08 - NotificationService now takes a ResendMailer
    // + NotificationEmailComposer too. Tests that don't care about the
    // email branch get a no-op mailer (real composer is fine; it just
    // renders Blade - no external calls).
    $mailer = Mockery::mock(ResendMailer::class)->shouldIgnoreMissing();
    $composer = app(NotificationEmailComposer::class);

    return new NotificationService($sms, $mailer, $composer);
}

it('creates a DB notification record', function () {
    Event::fake();
    $user = User::factory()->client()->create();
    $service = createNotificationService();

    $notification = $service->send(
        $user,
        NotificationType::OrderCreated,
        'New Order',
        'You have a new order',
        ['order_id' => 'test-123'],
        '/orders/test-123',
    );

    expect($notification)->toBeInstanceOf(Notification::class)
        ->and($notification->user_id)->toBe($user->id)
        ->and($notification->type)->toBe(NotificationType::OrderCreated)
        ->and($notification->title)->toBe('New Order')
        ->and($notification->body)->toBe('You have a new order')
        ->and($notification->data)->toBe(['order_id' => 'test-123'])
        ->and($notification->action_url)->toBe('/orders/test-123');

    $this->assertDatabaseCount('notifications', 1);
});

it('dispatches the FCM push job when user has token and push enabled', function () {
    Event::fake();
    Queue::fake();
    $user = User::factory()->client()->create([
        'fcm_token' => 'fake-fcm-token',
        'notification_preferences' => null, // uses defaults
    ]);

    $service = createNotificationService();
    $service->send($user, NotificationType::OrderCreated, 'New Order', 'Body text');

    Queue::assertPushed(SendPushNotification::class, fn (SendPushNotification $job): bool => $job->fcmToken === 'fake-fcm-token'
        && $job->title === 'New Order'
        && $job->body === 'Body text');
});

it('does not dispatch the FCM push job when user has push disabled', function () {
    Event::fake();
    Queue::fake();
    $user = User::factory()->client()->create([
        'fcm_token' => 'fake-fcm-token',
        'notification_preferences' => [
            'order_created' => ['push' => false, 'sms' => false],
        ],
    ]);

    $service = createNotificationService();
    $service->send($user, NotificationType::OrderCreated, 'New Order', 'Body text');

    Queue::assertNotPushed(SendPushNotification::class);
});

it('sends SMS when user is dormant and SMS enabled', function () {
    Event::fake();
    Queue::fake();
    $user = User::factory()->client()->create([
        'phone' => '+233200000001',
        'last_active_at' => now()->subHour(), // dormant
        // Use a type whose defaults still include sms (PaymentReceived
        // is on the multi-channel monetary tier per BE-NIDLO-NOTIF-09).
        'notification_preferences' => null,
    ]);

    $sms = Mockery::mock(SmsService::class);
    $sms->shouldReceive('send')
        ->once()
        ->with('+233200000001', Mockery::type('string'), Mockery::type('string'), Mockery::type('string'));

    $service = new NotificationService($sms, Mockery::mock(ResendMailer::class)->shouldIgnoreMissing(), app(NotificationEmailComposer::class));
    $service->send($user, NotificationType::PaymentReceived, 'Payment received', 'GHS 500 in.');
});

it('sends SMS on PaymentReceived for a dormant client (BE-NOTIF-12)', function () {
    // Key Ghana use case: client without the app open / installed should
    // still get an SMS for the highest-stakes monetary events. The
    // dormancy gate (last_active_at > 30 min ago) is what triggers SMS
    // - push alone won't reach a signed-out browser. Switched from
    // OrderStatusChanged to PaymentReceived after BE-NIDLO-NOTIF-09
    // pulled SMS out of the order-status default channel set (now
    // email + push) and reserved SMS for payments + payouts only.
    Event::fake();
    Queue::fake();
    $user = User::factory()->client()->create([
        'phone' => '+233241000900',
        'last_active_at' => now()->subDay(), // dormant
        'notification_preferences' => null,
    ]);

    $sms = Mockery::mock(SmsService::class);
    $sms->shouldReceive('send')
        ->once()
        ->with('+233241000900', Mockery::on(fn ($msg) => str_contains($msg, 'Nidlo:')
            && str_contains((string) $msg, 'Payment received')
        ), Mockery::type('string'), Mockery::type('string'));

    $service = new NotificationService($sms, Mockery::mock(ResendMailer::class)->shouldIgnoreMissing(), app(NotificationEmailComposer::class));
    $service->send(
        $user,
        NotificationType::PaymentReceived,
        'Payment received',
        'GHS 250 just landed.',
    );
});

it('does not send SMS when user is active', function () {
    Event::fake();
    Queue::fake();
    $user = User::factory()->client()->create([
        'phone' => '+233200000001',
        'last_active_at' => now()->subMinutes(5), // active
        'notification_preferences' => null,
    ]);

    $sms = Mockery::mock(SmsService::class);
    $sms->shouldNotReceive('send');

    $service = new NotificationService($sms, Mockery::mock(ResendMailer::class)->shouldIgnoreMissing(), app(NotificationEmailComposer::class));
    $service->send($user, NotificationType::OrderCreated, 'New Order', 'Body text');
});

it('suppresses push and SMS during quiet hours but still creates DB record', function () {
    Event::fake();
    Queue::fake();
    $now = now();
    $user = User::factory()->client()->create([
        'fcm_token' => 'fake-token',
        'phone' => '+233200000001',
        'last_active_at' => now()->subHour(),
        'quiet_hours_start' => $now->copy()->subHour()->format('H:i'),
        'quiet_hours_end' => $now->copy()->addHour()->format('H:i'),
    ]);

    $sms = Mockery::mock(SmsService::class);
    $sms->shouldNotReceive('send');

    $service = new NotificationService($sms, Mockery::mock(ResendMailer::class)->shouldIgnoreMissing(), app(NotificationEmailComposer::class));
    $notification = $service->send($user, NotificationType::OrderCreated, 'Test', 'Body');

    Queue::assertNotPushed(SendPushNotification::class);

    // DB record is always created
    expect($notification)->toBeInstanceOf(Notification::class);
    $this->assertDatabaseCount('notifications', 1);
});

it('returns correct unread count', function () {
    $user = User::factory()->client()->create();

    Notification::factory()->count(3)->create(['user_id' => $user->id]);
    Notification::factory()->read()->count(2)->create(['user_id' => $user->id]);

    expect($user->unreadNotificationsCount())->toBe(3);
});

it('marks notification as read', function () {
    $notification = Notification::factory()->create();

    expect($notification->isRead())->toBeFalse();

    $notification->markAsRead();

    expect($notification->fresh()->isRead())->toBeTrue()
        ->and($notification->fresh()->read_at)->not->toBeNull();
});
