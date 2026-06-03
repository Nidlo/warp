<?php

declare(strict_types=1);

use App\Logging\PiiLogProcessor;
use Monolog\Level;
use Monolog\LogRecord;

function makeRecord(array $context): LogRecord
{
    return new LogRecord(
        datetime: new DateTimeImmutable,
        channel: 'test',
        level: Level::Info,
        message: 'test message',
        context: $context,
    );
}

it('redacts top-level PII keys', function (): void {
    $processor = new PiiLogProcessor;

    $record = $processor(makeRecord([
        'phone' => '+233241111111',
        'email' => 'client@example.test',
        'order_id' => 'abc-123',
    ]));

    expect($record->context)->toMatchArray([
        'phone' => '[redacted]',
        'email' => '[redacted]',
        'order_id' => 'abc-123',
    ]);
});

it('recursively redacts nested PII inside arrays', function (): void {
    $processor = new PiiLogProcessor;

    $record = $processor(makeRecord([
        'gateway_call' => [
            'method' => 'POST',
            'metadata' => [
                'authorization_code' => 'AUTH_xyz',
                'phone' => '+233241111111',
            ],
        ],
    ]));

    expect($record->context['gateway_call']['metadata'])->toBe('[redacted]');
});

it('redacts the encryption-payload keys (body, metadata, wrapped_dek)', function (): void {
    $processor = new PiiLogProcessor;

    $record = $processor(makeRecord([
        'body' => 'meet me at 5pm',
        'metadata' => ['paystack' => '...'],
        'wrapped_dek' => 'base64ciphertext...',
        'safe_field' => 'untouched',
    ]));

    expect($record->context)->toMatchArray([
        'body' => '[redacted]',
        'metadata' => '[redacted]',
        'wrapped_dek' => '[redacted]',
        'safe_field' => 'untouched',
    ]);
});

it('is case-insensitive on key names', function (): void {
    $processor = new PiiLogProcessor;

    $record = $processor(makeRecord([
        'Phone' => '+233241111111',
        'EMAIL' => 'a@b.test',
    ]));

    expect($record->context)->toMatchArray([
        'Phone' => '[redacted]',
        'EMAIL' => '[redacted]',
    ]);
});

it('leaves the message and level untouched', function (): void {
    $processor = new PiiLogProcessor;
    $original = makeRecord(['phone' => '+233241111111']);

    $record = $processor($original);

    expect($record->message)->toBe('test message')
        ->and($record->level)->toBe(Level::Info)
        ->and($record->channel)->toBe('test');
});
