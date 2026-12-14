<?php

declare(strict_types=1);

use App\Services\Whatsapp\WhatsappClient;
use App\Services\Whatsapp\WhatsappException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

beforeEach(function () {
    config([
        'messaging.whatsapp.phone_number_id' => '1098',
        'messaging.whatsapp.access_token' => 'secret-access-token',
        'messaging.whatsapp.graph_version' => 'v21.0',
    ]);
});

function fakeGraph(int $status = 200, ?array $body = null): void
{
    Http::fake(['graph.facebook.com/*' => Http::response($body ?? ['messages' => [['id' => 'wamid.1']]], $status)]);
}

it('sends a text message to the number without its plus sign', function () {
    fakeGraph();

    expect(app(WhatsappClient::class)->sendText('+233241234567', 'Hello'))->toBe('wamid.1');

    Http::assertSent(fn (Request $request) => $request->url() === 'https://graph.facebook.com/v21.0/1098/messages'
        && $request->hasHeader('Authorization', 'Bearer secret-access-token')
        && $request['messaging_product'] === 'whatsapp'
        && $request['to'] === '233241234567'
        && $request['type'] === 'text'
        && $request['text'] === ['preview_url' => false, 'body' => 'Hello']);
});

it('sends the configured template with body and url button parameters', function () {
    config(['messaging.whatsapp.templates.order_stage_changed' => ['name' => 'order_stage_v2', 'language' => 'en_GB', 'category' => 'utility']]);
    fakeGraph();

    app(WhatsappClient::class)->sendTemplate('+233241234567', 'order_stage_changed', ['Order NID-1 is now Sewing'], 'abc?c=whatsapp&s=1');

    Http::assertSent(fn (Request $request) => $request['type'] === 'template'
        && $request['template'] === [
            'name' => 'order_stage_v2',
            'language' => ['code' => 'en_GB'],
            'components' => [
                ['type' => 'body', 'parameters' => [['type' => 'text', 'text' => 'Order NID-1 is now Sewing']]],
                ['type' => 'button', 'sub_type' => 'url', 'index' => '0', 'parameters' => [['type' => 'text', 'text' => 'abc?c=whatsapp&s=1']]],
            ],
        ]);
});

it('sends a code through the authentication template', function () {
    fakeGraph();

    app(WhatsappClient::class)->sendAuthenticationCode('+233241234567', '482913');

    Http::assertSent(fn (Request $request) => $request['template']['name'] === 'verification_code'
        && $request['template']['components'][0]['parameters'][0]['text'] === '482913'
        && $request['template']['components'][1]['parameters'][0]['text'] === '482913');
});

it('reads template categories and costs from config', function () {
    $client = app(WhatsappClient::class);

    expect($client->templateCategory('order_ready'))->toBe('utility')
        ->and($client->templateCategory('verification_code'))->toBe('authentication')
        ->and($client->templateCategory('unknown'))->toBeNull()
        ->and($client->costOf('utility'))->toBe(4600)
        ->and($client->costOf('marketing'))->toBe(25900)
        ->and($client->costOf('service'))->toBe(0);
});

it('throws with the status and meta code and logs neither token nor recipient', function () {
    fakeGraph(400, ['error' => ['code' => 131047, 'message' => 'Re-engagement message']]);
    Log::spy();

    try {
        app(WhatsappClient::class)->sendText('+233241234567', 'Hello');
        $this->fail('Expected a WhatsappException');
    } catch (WhatsappException $e) {
        expect($e->status)->toBe(400)->and($e->metaCode)->toBe(131047);
    }

    Log::shouldHaveReceived('warning')->withArgs(fn ($message, $context) => ! str_contains(json_encode($context), 'secret-access-token')
        && ! str_contains(json_encode($context), '241234567')
        && $context['meta_code'] === 131047);
});

it('refuses to send when not configured', function () {
    config(['messaging.whatsapp.access_token' => null]);
    Http::fake();

    expect(fn () => app(WhatsappClient::class)->sendText('+233241234567', 'Hi'))->toThrow(WhatsappException::class);
    Http::assertNothingSent();
});
