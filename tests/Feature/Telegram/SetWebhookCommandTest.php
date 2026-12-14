<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

it('registers the webhook url with the secret and message updates only', function () {
    config([
        'app.url' => 'https://api.nidlo.test/',
        'messaging.telegram.bot_token' => '123:abc',
        'messaging.telegram.webhook_secret' => 'hook-secret',
    ]);
    Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => true])]);

    $this->artisan('telegram:set-webhook')
        ->expectsOutput('Telegram webhook set to https://api.nidlo.test/api/webhooks/telegram.')
        ->assertSuccessful();

    Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/setWebhook')
        && $request['url'] === 'https://api.nidlo.test/api/webhooks/telegram'
        && $request['secret_token'] === 'hook-secret'
        && $request['allowed_updates'] === ['message']);
});

it('fails without calling telegram when the secret is missing', function () {
    config(['messaging.telegram.bot_token' => '123:abc', 'messaging.telegram.webhook_secret' => null]);
    Http::fake();

    $this->artisan('telegram:set-webhook')
        ->expectsOutput('Set TELEGRAM_BOT_TOKEN and TELEGRAM_WEBHOOK_SECRET first.')
        ->assertFailed();

    Http::assertNothingSent();
});

it('reports a refused webhook without the token', function () {
    config(['messaging.telegram.bot_token' => '123:abc', 'messaging.telegram.webhook_secret' => 'hook-secret']);
    Http::fake(['api.telegram.org/*' => Http::response(['ok' => false], 401)]);

    $this->artisan('telegram:set-webhook')
        ->expectsOutput('Telegram refused the webhook (HTTP 401).')
        ->assertFailed();
});
