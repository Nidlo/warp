<?php

declare(strict_types=1);

use App\Enums\DeliveryStatus;
use App\Enums\NotificationType;
use App\Models\ContactChannel;
use App\Models\DeliveryLog;
use App\Models\User;
use App\Services\Messaging\Channels\OutboundMessage;
use App\Services\Messaging\Channels\TelegramChannel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    config(['messaging.telegram.bot_token' => '123:abc']);
    $this->user = User::factory()->client()->create();
    $this->chat = ContactChannel::factory()->for($this->user)->create(['identifier' => '777']);
});

it('is available only for a linked, not stopped chat with the bot configured', function (): void {
    $channel = app(TelegramChannel::class);

    expect($channel->isAvailableFor($this->user))->toBeTrue()
        ->and($channel->isAvailableFor(User::factory()->create()))->toBeFalse();

    config(['messaging.telegram.bot_token' => null]);
    expect($channel->isAvailableFor($this->user))->toBeFalse();

    config(['messaging.telegram.bot_token' => '123:abc']);
    $this->chat->update(['stopped_at' => now()]);
    expect($channel->isAvailableFor($this->user))->toBeFalse();
});

it('sends the text with an open button and returns the message id', function (): void {
    Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 91]])]);
    $message = new OutboundMessage(NotificationType::OrderStatusChanged, 'Order update', 'Now Sewing', [], 'https://nidlo.test/orders/o1');

    $result = app(TelegramChannel::class)->send($this->user, $message);

    expect($result->ok)->toBeTrue()->and($result->providerMessageId)->toBe('91')->and($result->costMinor)->toBe(0);
    Http::assertSent(fn (Request $request) => $request['chat_id'] === '777'
        && $request['text'] === "Order update\nNow Sewing"
        && $request['reply_markup'] === ['inline_keyboard' => [[['text' => 'Open', 'url' => 'https://nidlo.test/orders/o1']]]]);
});

it('marks the chat stopped when the user blocked the bot', function (): void {
    Http::fake(['api.telegram.org/*' => Http::response(['ok' => false, 'error_code' => 403], 403)]);

    $result = app(TelegramChannel::class)->send($this->user, new OutboundMessage(NotificationType::OrderStatusChanged, 'T', 'B'));

    expect($result->ok)->toBeFalse()
        ->and($result->errorCode)->toBe('telegram_blocked')
        ->and($this->chat->fresh()->stopped_at)->not->toBeNull();
});

it('keeps the chat on other failures', function (): void {
    Http::fake(['api.telegram.org/*' => Http::response(['ok' => false], 500)]);

    $result = app(TelegramChannel::class)->send($this->user, new OutboundMessage(NotificationType::OrderStatusChanged, 'T', 'B'));

    expect($result->errorCode)->toBe('telegram_failed')->and($this->chat->fresh()->stopped_at)->toBeNull();
});

it('delivers an order update to telegram with a signed link and logs it sent', function (): void {
    Event::fake();
    config(['app.url' => 'https://api.nidlo.test']);
    Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 5]])]);
    $this->user->update(['fcm_token' => null, 'notification_preferences' => ['orders' => ['email' => false]]]);

    $notification = notificationService()->send($this->user, NotificationType::OrderStatusChanged, 'Order update', 'Now Sewing', actionUrl: '/orders/o1');

    Http::assertSent(fn (Request $request) => str_starts_with($request['reply_markup']['inline_keyboard'][0][0]['url'], "https://api.nidlo.test/n/{$notification->id}?c=telegram&s="));
    expect(DeliveryLog::query()->where('notification_id', $notification->id)->where('channel', 'telegram')->sole())
        ->status->toBe(DeliveryStatus::Sent)
        ->provider_message_id->toBe('5');
});
