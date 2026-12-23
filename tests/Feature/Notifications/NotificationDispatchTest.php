<?php

declare(strict_types=1);

use App\Enums\DeliveryStatus;
use App\Enums\NotificationType;
use App\Jobs\DeliverNotification;
use App\Models\DeliveryLog;
use App\Models\User;
use App\Services\Notification\ResendMailer;
use App\Services\Sms\SmsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Event::fake();
    config(['messaging.fallback_order' => ['push', 'telegram', 'whatsapp', 'email', 'sms']]);
});

function mailerReturning(?string $id, int &$calls): ResendMailer
{
    $mailer = Mockery::mock(ResendMailer::class);
    $mailer->allows('isConfigured')->andReturn(true);
    $mailer->allows('send')->andReturnUsing(function () use ($id, &$calls): ?string {
        $calls++;

        return $id;
    });

    return $mailer;
}

function smsReturning(bool $ok, int &$calls): SmsService
{
    $sms = Mockery::mock(SmsService::class);
    $sms->allows('send')->andReturnUsing(function () use ($ok, &$calls): bool {
        $calls++;

        return $ok;
    });

    return $sms;
}

function dormantClient(array $attributes = []): User
{
    return User::factory()->client()->create([
        'fcm_token' => 'tok',
        'email' => 'ama@example.com',
        'phone' => '+233241234567',
        'last_active_at' => now()->subHour(),
        ...$attributes,
    ]);
}

it('sends on every channel picked for the category and logs each without content', function (): void {
    $pushes = [];
    $emails = 0;
    $user = dormantClient();

    $notification = notificationService(mailer: mailerReturning('re_1', $emails), fcm: recordingFcm($pushes))
        ->send($user, NotificationType::OrderStatusChanged, 'Order update', 'Now Sewing');

    expect($pushes)->toHaveCount(1)->and($emails)->toBe(1);
    expect(DeliveryLog::query()->where('notification_id', $notification->id)->orderBy('channel')->get(['channel', 'category', 'status', 'provider_message_id'])->toArray())
        ->toBe([
            ['channel' => 'email', 'category' => 'orders', 'status' => 'sent', 'provider_message_id' => 're_1'],
            ['channel' => 'push', 'category' => 'orders', 'status' => 'sent', 'provider_message_id' => null],
        ]);
});

it('reads preferences when the job runs, not when it was queued', function (): void {
    $pushes = [];
    $emails = 0;
    $user = dormantClient();
    $service = notificationService(mailer: mailerReturning('re_1', $emails), fcm: recordingFcm($pushes));

    Queue::fake();
    $notification = $service->send($user, NotificationType::OrderStatusChanged, 'Order update', 'Now Sewing');
    $user->update(['notification_preferences' => ['orders' => ['push' => false]]]);

    (new DeliverNotification($notification->id))->handle($service);

    expect($pushes)->toBeEmpty()->and($emails)->toBe(1);
});

it('falls back in the configured order when every picked channel fails', function (): void {
    $pushes = [];
    $emails = 0;
    $texts = 0;
    $user = dormantClient(['notification_preferences' => ['orders' => ['email' => false]]]);

    $notification = notificationService(smsReturning(true, $texts), mailerReturning('re_1', $emails), recordingFcm($pushes, succeeds: false))
        ->send($user, NotificationType::OrderStatusChanged, 'Order update', 'Now Sewing');

    expect($pushes)->toHaveCount(1)
        ->and($emails)->toBe(0)
        ->and($texts)->toBe(1)
        ->and(DeliveryLog::query()->where('notification_id', $notification->id)->pluck('status', 'channel')->map->value->all())
        ->toEqual(['push' => 'failed', 'sms' => 'sent']);
});

it('does not fall back for chat messages', function (): void {
    $pushes = [];
    $emails = 0;
    $texts = 0;

    notificationService(smsReturning(true, $texts), mailerReturning('re_1', $emails), recordingFcm($pushes, succeeds: false))
        ->send(dormantClient(), NotificationType::MessageReceived, 'New message', 'Hi');

    expect($pushes)->toHaveCount(1)->and($emails)->toBe(0)->and($texts)->toBe(0);
});

it('never sends a channel twice when the job runs again', function (): void {
    $pushes = [];
    $emails = 0;
    $service = notificationService(mailer: mailerReturning('re_1', $emails), fcm: recordingFcm($pushes));

    $notification = $service->send(dormantClient(), NotificationType::OrderStatusChanged, 'Order update', 'Now Sewing');
    (new DeliverNotification($notification->id))->handle($service);

    expect($pushes)->toHaveCount(1)->and($emails)->toBe(1)
        ->and(DeliveryLog::query()->count())->toBe(2);
});

it('retries a channel that failed last time', function (): void {
    $pushes = [];
    $emails = 0;
    $service = notificationService(mailer: mailerReturning('re_1', $emails), fcm: recordingFcm($pushes));
    $user = dormantClient();

    Queue::fake();
    $notification = $service->send($user, NotificationType::OrderStatusChanged, 'Order update', 'Now Sewing');
    DeliveryLog::factory()->for($user)->create(['notification_id' => $notification->id, 'channel' => 'push', 'status' => DeliveryStatus::Failed]);

    (new DeliverNotification($notification->id))->handle($service);

    expect($pushes)->toHaveCount(1)
        ->and(DeliveryLog::query()->where('channel', 'push')->sole()->status)->toBe(DeliveryStatus::Sent);
});

it('sends nothing when the transaction that created it rolls back', function (): void {
    $pushes = [];
    $emails = 0;
    $service = notificationService(mailer: mailerReturning('re_1', $emails), fcm: recordingFcm($pushes));
    $user = dormantClient();

    try {
        DB::transaction(function () use ($service, $user): void {
            $service->send($user, NotificationType::OrderStatusChanged, 'Order update', 'Now Sewing');

            throw new RuntimeException('order save failed');
        });
    } catch (RuntimeException) {
    }

    expect($pushes)->toBeEmpty()->and($emails)->toBe(0)
        ->and(DeliveryLog::query()->count())->toBe(0);
});
