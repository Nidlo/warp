<?php

declare(strict_types=1);

use App\Enums\MessageChannel;
use App\Enums\MessageStatus;
use App\Models\OutboundMessage;
use App\Services\Notification\ResendMailer;
use App\Services\Sms\SmsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Cache::flush();
});

it('logs a sent SMS with the body encrypted at rest', function (): void {
    Http::fake(['sms.arkesel.com/*' => Http::response(['status' => 'success', 'data' => [['id' => 'ark-123']]], 200)]);

    $ok = app(SmsService::class)->send('+233241234567', 'Your order 123456 is ready for pickup.', 'order_status');

    expect($ok)->toBeTrue();

    $row = OutboundMessage::query()->firstOrFail();
    expect($row->channel)->toBe(MessageChannel::Sms);
    expect($row->category)->toBe('order_status');
    expect($row->status)->toBe(MessageStatus::Sent);
    expect($row->provider)->toBe('arkesel');
    expect($row->body)->toContain('123456');

    // Raw column must be ciphertext (envelope prefix), never plaintext.
    $raw = (string) DB::table('outbound_messages')->where('id', $row->id)->value('body');
    expect($raw)->toStartWith('v1:');
    expect($raw)->not->toContain('123456');
});

it('logs a failed SMS when both gateways fail', function (): void {
    Http::fake([
        'sms.arkesel.com/*' => Http::response('nope', 500),
        'smsc.hubtel.com/*' => Http::response('nope', 500),
    ]);

    $ok = app(SmsService::class)->send('+233241234567', 'hi', 'general');

    expect($ok)->toBeFalse();
    $row = OutboundMessage::query()->firstOrFail();
    expect($row->status)->toBe(MessageStatus::Failed);
    expect($row->error)->not->toBeNull();
});

it('logs an email send even when no Resend key is configured (dev path)', function (): void {
    config(['services.resend.key' => '']);

    app(ResendMailer::class)->send('ama@example.com', 'Subject', '<p>Hello</p>', null, 'order.created');

    $row = OutboundMessage::query()->where('channel', MessageChannel::Email->value)->firstOrFail();
    expect($row->category)->toBe('order.created');
    expect($row->recipient)->toBe('ama@example.com');
    expect($row->meta['skipped'] ?? null)->toBe('no_api_key');
});

it('re-sends via resend() and bumps the attempt count on the same row', function (): void {
    Http::fake(['sms.arkesel.com/*' => Http::response(['data' => [['id' => 'ark-1']]], 200)]);
    app(SmsService::class)->send('+233241234567', 'hi', 'general');
    $row = OutboundMessage::query()->firstOrFail();
    expect($row->attempts)->toBe(1);

    app(SmsService::class)->resend($row->fresh());

    $row->refresh();
    expect($row->attempts)->toBe(2);
    expect($row->status)->toBe(MessageStatus::Sent);
    expect(OutboundMessage::query()->count())->toBe(1);
});
