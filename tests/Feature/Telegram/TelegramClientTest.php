<?php

declare(strict_types=1);

use App\Services\Telegram\TelegramClient;
use App\Services\Telegram\TelegramException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

beforeEach(function () {
    config(['messaging.telegram.bot_token' => '123:secret-token']);
});

it('sends a message with a share-contact keyboard and returns the message id', function () {
    Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 42]])]);

    $id = app(TelegramClient::class)->sendMessage('555', 'Hi', TelegramClient::shareContactKeyboard('Share my number'));

    expect($id)->toBe('42');
    Http::assertSent(fn (Request $request) => $request->url() === 'https://api.telegram.org/bot123:secret-token/sendMessage'
        && $request['chat_id'] === '555'
        && $request['text'] === 'Hi'
        && $request['reply_markup']['keyboard'][0][0] === ['text' => 'Share my number', 'request_contact' => true]
        && $request['reply_markup']['one_time_keyboard'] === true);
});

it('builds one inline url button per row', function () {
    expect(TelegramClient::linkButtons([['Open', 'https://a.test/1'], ['Open', 'https://a.test/2']]))
        ->toBe(['inline_keyboard' => [
            [['text' => 'Open', 'url' => 'https://a.test/1']],
            [['text' => 'Open', 'url' => 'https://a.test/2']],
        ]]);
});

it('throws a typed error with the status and never logs the token', function () {
    Http::fake(['api.telegram.org/*' => Http::response(['ok' => false, 'error_code' => 403, 'description' => 'Forbidden: bot was blocked by the user'], 403)]);
    Log::spy();

    try {
        app(TelegramClient::class)->sendMessage('555', 'Hi');
        $this->fail('Expected a TelegramException');
    } catch (TelegramException $e) {
        expect($e->status)->toBe(403)
            ->and($e->isBlocked())->toBeTrue()
            ->and($e->getMessage())->not->toContain('secret-token');
    }

    Log::shouldHaveReceived('warning')->withArgs(fn ($message, $context) => ! str_contains(json_encode($context), 'secret-token'));
});

it('refuses to call the api without a token', function () {
    config(['messaging.telegram.bot_token' => null]);
    Http::fake();

    expect(fn () => app(TelegramClient::class)->sendMessage('555', 'Hi'))->toThrow(TelegramException::class);
    Http::assertNothingSent();
});
