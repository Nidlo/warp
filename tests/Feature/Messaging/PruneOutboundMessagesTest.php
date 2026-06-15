<?php

declare(strict_types=1);

use App\Enums\MessageChannel;
use App\Enums\MessageStatus;
use App\Models\OutboundMessage;
use App\Services\Messaging\MessagingRetentionSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Cache::flush();
});

function makeOutboundMessage(string $createdAtDaysAgo): OutboundMessage
{
    $row = OutboundMessage::create([
        'channel' => MessageChannel::Sms,
        'category' => 'general',
        'provider' => 'arkesel',
        'recipient' => '+233241234567',
        'body' => 'body',
        'status' => MessageStatus::Sent,
    ]);

    $row->forceFill(['created_at' => now()->subDays((int) $createdAtDaysAgo)])->saveQuietly();

    return $row;
}

it('deletes rows older than the retention window and keeps newer ones', function (): void {
    app(MessagingRetentionSettings::class)->setDays(7);
    Cache::flush();

    $old = makeOutboundMessage('10');
    $fresh = makeOutboundMessage('2');

    $this->artisan('messaging:prune')->assertSuccessful();

    expect(OutboundMessage::query()->find($old->id))->toBeNull();
    expect(OutboundMessage::query()->find($fresh->id))->not->toBeNull();
});

it('uses the config default when no override is set', function (): void {
    config(['messaging.retention_days' => 30]);

    $old = makeOutboundMessage('40');
    $fresh = makeOutboundMessage('20');

    $this->artisan('messaging:prune')->assertSuccessful();

    expect(OutboundMessage::query()->find($old->id))->toBeNull();
    expect(OutboundMessage::query()->find($fresh->id))->not->toBeNull();
});
