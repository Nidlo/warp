<?php

declare(strict_types=1);

use App\Enums\DeliveryStatus;
use App\Enums\NotificationType;
use App\Models\ContactChannel;
use App\Models\DeliveryLog;
use App\Models\User;
use App\Services\Messaging\Channels\OutboundMessage;
use App\Services\Messaging\Channels\WhatsappChannel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    config([
        'app.url' => 'https://api.nidlo.test',
        'messaging.whatsapp.phone_number_id' => '1098',
        'messaging.whatsapp.access_token' => 'token',
    ]);
    Http::fake(['graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.out']]])]);
    $this->user = User::factory()->client()->create();
    $this->number = ContactChannel::factory()->whatsapp()->for($this->user)->create(['identifier' => '+233241234567']);
});

function orderUpdate(string $status = 'sewing', ?string $notificationId = null): OutboundMessage
{
    return new OutboundMessage(
        NotificationType::OrderStatusChanged,
        'Order update',
        'Order NID-6692EA4E is now Sewing',
        ['order_id' => 'o1', 'status' => $status],
        'https://nidlo.test/orders/o1',
        $notificationId,
    );
}

it('picks a template by notification type and order status', function (NotificationType $type, array $data, ?string $template): void {
    expect((new OutboundMessage($type, 'T', 'B', $data))->templateHint())->toBe($template);
})->with([
    'confirmed' => [NotificationType::OrderStatusChanged, ['status' => 'confirmed'], 'order_accepted'],
    'ready' => [NotificationType::OrderStatusChanged, ['status' => 'ready'], 'order_ready'],
    'other stage' => [NotificationType::OrderStatusChanged, ['status' => 'sewing'], 'order_stage_changed'],
    'payment' => [NotificationType::PaymentReceived, [], 'payment_received'],
    'payment confirmed' => [NotificationType::PaymentConfirmed, [], 'payment_received'],
    'chat message' => [NotificationType::MessageReceived, [], null],
]);

it('sends free text inside the 24 hour window', function (): void {
    $this->number->update(['last_inbound_at' => now()->subHours(3)]);

    $result = app(WhatsappChannel::class)->send($this->user, orderUpdate());

    expect($result)->ok->toBeTrue()->providerMessageId->toBe('wamid.out')->costMinor->toBe(0);
    Http::assertSent(fn (Request $request) => $request['type'] === 'text'
        && $request['text']['body'] === "Order update\nOrder NID-6692EA4E is now Sewing\nhttps://nidlo.test/orders/o1");
});

it('sends the approved template outside the window at the utility rate', function (): void {
    $this->number->update(['last_inbound_at' => now()->subDays(2)]);

    $result = app(WhatsappChannel::class)->send($this->user, orderUpdate('ready', 'n-1'));

    expect($result)->ok->toBeTrue()->costMinor->toBe(4600);
    Http::assertSent(fn (Request $request) => $request['type'] === 'template'
        && $request['template']['name'] === 'order_ready'
        && $request['template']['components'][0]['parameters'][0]['text'] === 'Order NID-6692EA4E is now Sewing'
        && str_starts_with($request['template']['components'][1]['parameters'][0]['text'], 'n-1?c=whatsapp&s='));
});

it('fails without sending when no template fits outside the window', function (): void {
    $result = app(WhatsappChannel::class)->send($this->user, new OutboundMessage(NotificationType::MessageReceived, 'New message', 'Hi'));

    expect($result)->ok->toBeFalse()->errorCode->toBe('template_missing');
    Http::assertNothingSent();
});

it('is unavailable for a stopped number or without credentials', function (): void {
    $channel = app(WhatsappChannel::class);
    expect($channel->isAvailableFor($this->user))->toBeTrue();

    $this->number->update(['stopped_at' => now()]);
    expect($channel->isAvailableFor($this->user))->toBeFalse();

    $this->number->update(['stopped_at' => null]);
    config(['messaging.whatsapp.access_token' => null]);
    expect($channel->isAvailableFor($this->user))->toBeFalse();
});

it('logs a template delivery with its cost when an order update fires', function (): void {
    Event::fake();
    $this->user->update(['fcm_token' => null, 'notification_preferences' => ['orders' => ['email' => false]]]);

    $notification = notificationService()->send(
        $this->user,
        NotificationType::OrderStatusChanged,
        'Order update',
        'Order NID-6692EA4E is now Sewing',
        ['order_id' => 'o1', 'status' => 'sewing'],
        '/orders/o1',
    );

    expect(DeliveryLog::query()->where('notification_id', $notification->id)->where('channel', 'whatsapp')->sole())
        ->status->toBe(DeliveryStatus::Sent)
        ->provider_message_id->toBe('wamid.out')
        ->cost_estimate_minor->toBe(4600);
    Http::assertSent(fn (Request $request) => $request['template']['name'] === 'order_stage_changed');
});
