<?php

declare(strict_types=1);

use App\Enums\DeliveryStatus;
use App\Enums\NotificationType;
use App\Models\DeliveryLog;
use App\Models\Notification;
use App\Models\User;
use App\Services\Messaging\DeepLink;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    config(['app.url' => 'https://api.nidlo.test', 'app.frontend_url' => 'https://nidlo.test']);
});

function deepLinkedNotification(?string $actionUrl = '/orders/abc-123'): Notification
{
    return Notification::factory()->create(['action_url' => $actionUrl]);
}

it('lands on the screen, marks the notification read and the delivery read', function (): void {
    $notification = deepLinkedNotification();
    $log = DeliveryLog::factory()->create(['notification_id' => $notification->id, 'user_id' => $notification->user_id, 'channel' => 'push']);

    $this->get(DeepLink::for($notification->id, 'push'))
        ->assertRedirect('https://nidlo.test/orders/abc-123');

    expect($notification->fresh()->read_at)->not->toBeNull()
        ->and($log->fresh()->status)->toBe(DeliveryStatus::Read);
});

it('keeps links short', function (): void {
    expect(strlen(DeepLink::for(deepLinkedNotification()->id, 'telegram')))->toBeLessThan(120);
});

it('refuses a changed signature or channel', function (string $query): void {
    $notification = deepLinkedNotification();
    $valid = DeepLink::for($notification->id, 'push');
    parse_str((string) parse_url($valid, PHP_URL_QUERY), $params);

    $tampered = match ($query) {
        'signature' => "/n/{$notification->id}?c=push&s=".str_repeat('0', 16),
        'channel' => "/n/{$notification->id}?c=sms&s={$params['s']}",
        'missing' => "/n/{$notification->id}",
    };

    $this->get($tampered)->assertRedirect('https://nidlo.test/notifications');
    expect($notification->fresh()->read_at)->toBeNull();
})->with(['signature', 'channel', 'missing']);

it('refuses a link past its lifetime', function (): void {
    $notification = deepLinkedNotification();
    $notification->forceFill(['created_at' => now()->subDays(31)])->save();

    $this->get(DeepLink::for($notification->id, 'push'))->assertRedirect('https://nidlo.test/notifications');
    expect($notification->fresh()->read_at)->toBeNull();
});

it('sends an unknown notification to the list', function (): void {
    $this->get('/n/not-a-uuid?c=push&s=abc')->assertRedirect('https://nidlo.test/notifications');
    $this->get('/n/'.fake()->uuid().'?c=push&s=abc')->assertRedirect('https://nidlo.test/notifications');
});

it('never redirects off the frontend', function (string $actionUrl): void {
    $notification = deepLinkedNotification($actionUrl);

    $this->get(DeepLink::for($notification->id, 'push'))->assertRedirect('https://nidlo.test/notifications');
})->with(['//evil.com', "/\tevil.com", '/\\evil.com', 'https://evil.com/x', 'evil.com']);

it('drops an off-site action url when the notification is created', function (string $actionUrl): void {
    Event::fake();

    $notification = notificationService()->send(User::factory()->create(), NotificationType::OrderCreated, 'New order', 'Body', [], $actionUrl);

    expect($notification->action_url)->toBeNull();
})->with(['//evil.com', 'https://evil.com', "/orders/\n1"]);

it('puts the signed link in push and sms, and the plain link in email', function (): void {
    Event::fake();
    $pushes = [];
    $texts = [];
    $html = null;
    $sms = Mockery::mock(App\Services\Sms\SmsService::class);
    $sms->allows('send')->andReturnUsing(function (string $phone, string $message) use (&$texts): bool {
        $texts[] = $message;

        return true;
    });
    $mailer = Mockery::mock(App\Services\Notification\ResendMailer::class);
    $mailer->allows('isConfigured')->andReturn(true);
    $mailer->allows('send')->andReturnUsing(function (string $to, string $subject, string $body) use (&$html): string {
        $html = $body;

        return 're_1';
    });
    $user = User::factory()->client()->create(['fcm_token' => 'tok', 'phone' => '+233241234567', 'last_active_at' => now()->subHour()]);

    $notification = notificationService($sms, $mailer, recordingFcm($pushes))
        ->send($user, NotificationType::PaymentReceived, 'Payment received', 'GHS 250', [], '/orders/abc-123');

    expect($pushes[0]['data']['click_action'])->toBe(DeepLink::for($notification->id, 'push'))
        ->and($texts[0])->toContain(DeepLink::for($notification->id, 'sms'))
        ->and($html)->toContain('href="https://nidlo.test/orders/abc-123"');
});
