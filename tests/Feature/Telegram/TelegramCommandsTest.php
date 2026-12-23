<?php

declare(strict_types=1);

use App\Enums\ConsentSource;
use App\Models\ContactChannel;
use App\Models\NotificationConsent;
use App\Models\Order;
use App\Models\User;
use App\Services\Telegram\TelegramUpdateHandler;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

beforeEach(function () {
    config(['messaging.telegram.bot_token' => '123:abc', 'app.frontend_url' => 'https://nidlo.test']);
    Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 1]])]);

    $this->user = User::factory()->create();
    $this->channel = ContactChannel::factory()->for($this->user)->create(['identifier' => '777']);
});

function sendToBot(string $text, int $chat = 777): void
{
    app(TelegramUpdateHandler::class)->handle(['update_id' => 1, 'message' => [
        'message_id' => 1,
        'from' => ['id' => $chat],
        'chat' => ['id' => $chat, 'type' => 'private'],
        'text' => $text,
    ]]);
}

function lastBotReply(): array
{
    return Http::recorded()->last()[0]->data();
}

it('lists the latest five orders with an open button each', function () {
    $orders = collect(range(1, 6))->map(fn (int $i) => Order::factory()->create([
        'client_id' => $this->user->id,
        'status' => 'sewing',
        'created_at' => now()->subDays(10 - $i),
    ]));
    Order::factory()->create(['designer_id' => $this->user->id, 'status' => 'ready', 'created_at' => now()]);
    Order::factory()->create();

    sendToBot('/orders');

    $reply = lastBotReply();
    $newest = Order::query()->latest()->where('designer_id', $this->user->id)->first();
    expect($reply['text'])->toStartWith("Your latest orders:\n".$newest->displayReference().': Ready')
        ->and(substr_count($reply['text'], 'NID-'))->toBe(5)
        ->and($reply['text'])->not->toContain($orders->first()->displayReference())
        ->and($reply['reply_markup']['inline_keyboard'])->toHaveCount(5)
        ->and($reply['reply_markup']['inline_keyboard'][0][0])
        ->toBe(['text' => 'Open '.$newest->displayReference(), 'url' => 'https://nidlo.test/orders/'.$newest->id]);
});

it('shows one of the user\'s orders by its reference', function () {
    $order = Order::factory()->create(['client_id' => $this->user->id, 'status' => 'fabric_ready']);

    sendToBot('/order '.$order->displayReference());

    expect(lastBotReply())
        ->text->toBe($order->displayReference().': Fabric Ready')
        ->reply_markup->toBe(['inline_keyboard' => [[['text' => 'Open '.$order->displayReference(), 'url' => 'https://nidlo.test/orders/'.$order->id]]]]);
});

it('does not reveal another user\'s order', function () {
    $theirs = Order::factory()->create();

    sendToBot('/order '.$theirs->displayReference());

    expect(lastBotReply()['text'])->toBe('Order not found.');
});

it('answers an unlinked chat with the sign-up link only', function (string $text) {
    Order::factory()->create(['client_id' => $this->user->id]);

    sendToBot($text, chat: 999);

    expect(Http::recorded())->toHaveCount(1)
        ->and(lastBotReply()['text'])->toBe('Welcome to Nidlo. Sign up or sign in at https://nidlo.test/auth, then tap "Connect Telegram" in the app to link this chat.');
})->with(['/start', '/orders', 'hello']);

it('stops telegram messages and records the consent', function () {
    sendToBot('/stop');

    expect($this->channel->fresh()->stopped_at)->not->toBeNull()
        ->and(NotificationConsent::query()->where('user_id', $this->user->id)->sole())
        ->channel->toBe('telegram')->granted->toBeFalse()->source->toBe(ConsentSource::TelegramStop)
        ->and(lastBotReply()['text'])->toStartWith('Nidlo will not message you here any more.');

    sendToBot('/orders');

    expect(lastBotReply()['text'])->toStartWith('Welcome to Nidlo.');
});

it('answers help for anything else', function () {
    sendToBot('what is happening');

    Http::assertSent(fn (Request $request) => str_starts_with($request['text'], "Nidlo on Telegram:\n/orders"));
});
