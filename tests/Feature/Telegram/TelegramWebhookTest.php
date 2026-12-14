<?php

declare(strict_types=1);

use App\Services\Telegram\TelegramUpdateHandler;

beforeEach(function () {
    config(['messaging.telegram.webhook_secret' => 'hook-secret']);
    $this->handler = Mockery::spy(TelegramUpdateHandler::class);
    app()->instance(TelegramUpdateHandler::class, $this->handler);
    $this->update = ['update_id' => 1001, 'message' => ['message_id' => 1, 'chat' => ['id' => 555], 'text' => '/help']];
});

it('hands a verified update to the handler', function () {
    $this->postJson('/api/webhooks/telegram', $this->update, ['X-Telegram-Bot-Api-Secret-Token' => 'hook-secret'])
        ->assertOk();

    $this->handler->shouldHaveReceived('handle')->once()->with($this->update);
});

it('answers 401 and parses nothing with a wrong or missing secret', function (array $headers) {
    $this->postJson('/api/webhooks/telegram', $this->update, $headers)->assertUnauthorized();

    $this->handler->shouldNotHaveReceived('handle');
})->with([
    'wrong' => [['X-Telegram-Bot-Api-Secret-Token' => 'guess']],
    'missing' => [[]],
]);

it('answers 401 when no secret is configured', function () {
    config(['messaging.telegram.webhook_secret' => null]);

    $this->postJson('/api/webhooks/telegram', $this->update, ['X-Telegram-Bot-Api-Secret-Token' => ''])
        ->assertUnauthorized();
});

it('ignores a repeated update id', function () {
    $headers = ['X-Telegram-Bot-Api-Secret-Token' => 'hook-secret'];

    $this->postJson('/api/webhooks/telegram', $this->update, $headers)->assertOk();
    $this->postJson('/api/webhooks/telegram', $this->update, $headers)->assertOk();

    $this->handler->shouldHaveReceived('handle')->once();
});

it('still answers 200 when handling fails', function () {
    $this->handler->shouldReceive('handle')->andThrow(new RuntimeException('boom'));

    $this->postJson('/api/webhooks/telegram', $this->update, ['X-Telegram-Bot-Api-Secret-Token' => 'hook-secret'])
        ->assertOk();
});

it('forwards a testing payload with the secret added', function () {
    $this->postJson('/__testing/telegram', $this->update)->assertOk();

    $this->handler->shouldHaveReceived('handle')->once();
});
