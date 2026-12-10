<?php

declare(strict_types=1);

use App\Enums\MessageChannel;
use App\Enums\MessageStatus;
use App\Models\OutboundMessage;
use App\Services\Messaging\OutboundMessageLogger;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/**
 * Support staff can read the outbound-message log. A one-time code stored
 * there would let them sign in as the recipient, so it is never stored.
 */
it('withholds the body of code-carrying messages', function (string $category): void {
    $row = app(OutboundMessageLogger::class)->record(
        channel: MessageChannel::Sms,
        category: $category,
        recipient: '+233241234567',
        body: 'Your Nidlo verification code is: 482913. It expires in 5 minutes.',
        status: MessageStatus::Sent,
    );

    $stored = OutboundMessage::query()->findOrFail($row->id);
    expect($stored->body)->toBe(OutboundMessageLogger::REDACTED_BODY)
        ->and($stored->body)->not->toContain('482913');
})->with(['otp', 'admin_login_code']);

it('keeps the body of ordinary notifications', function (): void {
    $row = app(OutboundMessageLogger::class)->record(
        channel: MessageChannel::Sms,
        category: 'order_status',
        recipient: '+233241234567',
        body: 'Your order is ready for pickup.',
        status: MessageStatus::Sent,
    );

    expect(OutboundMessage::query()->findOrFail($row->id)->body)
        ->toBe('Your order is ready for pickup.');
});
