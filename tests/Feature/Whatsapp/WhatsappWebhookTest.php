<?php

declare(strict_types=1);

use App\Enums\DeliveryStatus;
use App\Models\DeliveryLog;
use App\Services\Whatsapp\WhatsappInboundHandler;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    config(['messaging.whatsapp.verify_token' => 'verify-me', 'messaging.whatsapp.app_secret' => 'app-secret']);
    $this->inbound = Mockery::spy(WhatsappInboundHandler::class);
    app()->instance(WhatsappInboundHandler::class, $this->inbound);
});

function whatsappPayload(array $value): string
{
    return json_encode(['object' => 'whatsapp_business_account', 'entry' => [['id' => 'waba', 'changes' => [['field' => 'messages', 'value' => $value]]]]]);
}

function postSigned(string $body, ?string $signature = null): Illuminate\Testing\TestResponse
{
    $headers = ['CONTENT_TYPE' => 'application/json'];
    if ($signature !== '') {
        $headers['HTTP_X_HUB_SIGNATURE_256'] = $signature ?? 'sha256='.hash_hmac('sha256', $body, 'app-secret');
    }

    return test()->call('POST', '/api/webhooks/whatsapp', [], [], [], $headers, $body);
}

function statusUpdate(string $id, string $status, array $extra = []): string
{
    return whatsappPayload(['statuses' => [['id' => $id, 'status' => $status, 'recipient_id' => '233241234567', ...$extra]]]);
}

it('echoes the challenge for the right verify token', function () {
    $this->get('/api/webhooks/whatsapp?hub.mode=subscribe&hub.verify_token=verify-me&hub.challenge=1158201444')
        ->assertOk()
        ->assertSeeText('1158201444')
        ->assertHeader('Content-Type', 'text/plain; charset=UTF-8');
});

it('answers 403 to a wrong token or an unsafe challenge', function (string $query) {
    $this->get('/api/webhooks/whatsapp?'.$query)->assertForbidden();
})->with([
    'wrong token' => ['hub.mode=subscribe&hub.verify_token=guess&hub.challenge=1'],
    'no token' => ['hub.mode=subscribe&hub.challenge=1'],
    'script challenge' => ['hub.mode=subscribe&hub.verify_token=verify-me&hub.challenge=%3Cscript%3E'],
]);

it('hands a signed inbound message to the inbound handler', function () {
    $message = ['from' => '233241234567', 'id' => 'wamid.in1', 'type' => 'text', 'text' => ['body' => 'hello']];

    postSigned(whatsappPayload(['messages' => [$message]]))->assertOk();

    $this->inbound->shouldHaveReceived('handle')->once()->with($message);
});

it('answers 401 and parses nothing with a bad or missing signature', function (string $signature) {
    postSigned(whatsappPayload(['messages' => [['from' => '1', 'id' => 'wamid.x']]]), $signature)->assertUnauthorized();

    $this->inbound->shouldNotHaveReceived('handle');
})->with(['wrong' => ['sha256='.str_repeat('0', 64)], 'missing' => ['']]);

it('handles a repeated message id once', function () {
    $body = whatsappPayload(['messages' => [['from' => '233241234567', 'id' => 'wamid.dup', 'type' => 'text', 'text' => ['body' => 'hi']]]]);

    postSigned($body)->assertOk();
    postSigned($body)->assertOk();

    $this->inbound->shouldHaveReceived('handle')->once();
});

it('moves the delivery log forward only', function () {
    $log = DeliveryLog::factory()->create(['channel' => 'whatsapp', 'provider_message_id' => 'wamid.out1', 'status' => DeliveryStatus::Sent]);

    postSigned(statusUpdate('wamid.out1', 'read'))->assertOk();
    postSigned(statusUpdate('wamid.out1', 'delivered'))->assertOk();

    expect($log->fresh()->status)->toBe(DeliveryStatus::Read);
});

it('stores the failure code on a failed status', function () {
    $log = DeliveryLog::factory()->create(['channel' => 'whatsapp', 'provider_message_id' => 'wamid.out2', 'status' => DeliveryStatus::Sent]);

    postSigned(statusUpdate('wamid.out2', 'failed', ['errors' => [['code' => 131026, 'title' => 'Message undeliverable']]]))->assertOk();

    expect($log->fresh())->status->toBe(DeliveryStatus::Failed)->error_code->toBe('whatsapp_131026');
});

it('ignores statuses for unknown messages', function () {
    postSigned(statusUpdate('wamid.unknown', 'delivered'))->assertOk();

    expect(DeliveryLog::query()->count())->toBe(0);
});

it('forwards a testing payload with a valid signature', function () {
    $this->postJson('/__testing/whatsapp', json_decode(whatsappPayload(['messages' => [['from' => '233241234567', 'id' => 'wamid.t1']]]), true))
        ->assertOk();

    $this->inbound->shouldHaveReceived('handle')->once();
});
