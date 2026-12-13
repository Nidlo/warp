<?php

declare(strict_types=1);

use App\Enums\NotificationType;
use App\Models\User;
use App\Services\Messaging\Channels\ChannelRegistry;
use App\Services\Messaging\Channels\EmailChannel;
use App\Services\Messaging\Channels\InAppChannel;
use App\Services\Messaging\Channels\OutboundMessage;
use App\Services\Messaging\Channels\PushChannel;
use App\Services\Messaging\Channels\SmsChannel;
use App\Services\Notification\FcmService;
use App\Services\Notification\NotificationEmailComposer;
use App\Services\Notification\NotificationService;
use App\Services\Notification\ResendMailer;
use App\Services\Sms\SmsService;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function outbound(NotificationType $type = NotificationType::OrderStatusChanged): OutboundMessage
{
    return new OutboundMessage($type, 'Order update', 'Your order is now Sewing', ['order_id' => 'o1'], 'https://nidlo.test/orders/o1');
}

it('registers every driver under its preference key', function (): void {
    expect(array_keys(app(ChannelRegistry::class)->all()))->toBe(['in_app', 'push', 'email', 'sms', 'telegram', 'whatsapp'])
        ->and(app(ChannelRegistry::class)->get('messenger'))->toBeNull();
});

it('always lands in-app', function (): void {
    $channel = app(InAppChannel::class);

    expect($channel->isAvailableFor(User::factory()->make()))->toBeTrue()
        ->and($channel->send(User::factory()->make(), outbound())->ok)->toBeTrue();
});

it('pushes with the link as click action and maps failure to an error code', function (): void {
    $fcm = Mockery::mock(FcmService::class);
    $fcm->allows('isConfigured')->andReturn(true);
    $fcm->expects('send')->with('tok', 'Order update', 'Your order is now Sewing', ['order_id' => 'o1', 'click_action' => 'https://nidlo.test/orders/o1'])->andReturn(true);
    $fcm->expects('send')->andReturn(false);
    $channel = new PushChannel($fcm);
    $user = User::factory()->make(['fcm_token' => 'tok']);

    expect($channel->isAvailableFor($user))->toBeTrue()
        ->and($channel->isAvailableFor(User::factory()->make(['fcm_token' => null])))->toBeFalse()
        ->and($channel->send($user, outbound())->ok)->toBeTrue()
        ->and($channel->send($user, outbound())->errorCode)->toBe('push_failed');
});

it('is unavailable for push when firebase is not configured', function (): void {
    $fcm = Mockery::mock(FcmService::class);
    $fcm->allows('isConfigured')->andReturn(false);

    expect((new PushChannel($fcm))->isAvailableFor(User::factory()->make(['fcm_token' => 'tok'])))->toBeFalse();
});

it('emails through resend with the provider id and never throws', function (): void {
    $mailer = Mockery::mock(ResendMailer::class);
    $mailer->allows('isConfigured')->andReturn(true);
    $mailer->expects('send')->andReturn('re_123');
    $mailer->expects('send')->andThrow(new RuntimeException('boom'));
    app()->instance(ResendMailer::class, $mailer);
    $channel = app(EmailChannel::class);
    $user = User::factory()->create(['email' => 'ama@example.com']);

    expect($channel->isAvailableFor($user))->toBeTrue()
        ->and($channel->isAvailableFor(User::factory()->make(['email' => null])))->toBeFalse()
        ->and($channel->send($user, outbound())->providerMessageId)->toBe('re_123')
        ->and($channel->send($user, outbound())->errorCode)->toBe('email_failed');
});

it('composes a review reminder email', function (): void {
    $payload = app(NotificationEmailComposer::class)->compose(User::factory()->create(), NotificationType::ReviewReminder, 'Rate your order', 'Tell us how it went', [], 'https://nidlo.test/orders/o1/review');

    expect($payload['subject'])->toBe('How did your order turn out?')
        ->and($payload['html'])->toContain('Leave a review');
});

it('texts the composed sms and maps failure to an error code', function (): void {
    $sms = Mockery::mock(SmsService::class);
    $expected = NotificationService::composeSmsMessage('Order update', 'Your order is now Sewing', 'https://nidlo.test/orders/o1', route('notifications.preferences-link'));
    $sms->expects('send')->with('+233241234567', $expected, 'order_status_changed', Mockery::any())->andReturn(true);
    $sms->expects('send')->andThrow(new RuntimeException('gateway down'));
    $channel = new SmsChannel($sms);
    $user = User::factory()->make(['phone' => '+233241234567']);

    expect($channel->isAvailableFor($user))->toBeTrue()
        ->and($channel->isAvailableFor(User::factory()->make(['phone' => null])))->toBeFalse()
        ->and($channel->send($user, outbound())->ok)->toBeTrue()
        ->and($channel->send($user, outbound())->errorCode)->toBe('sms_failed');
});
