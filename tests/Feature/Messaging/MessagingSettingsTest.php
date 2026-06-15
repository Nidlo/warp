<?php

declare(strict_types=1);

use App\Models\SystemSetting;
use App\Services\Messaging\MessagingRetentionSettings;
use App\Services\Notification\MailProviderSettings;
use App\Services\Sms\ArkeselSmsGateway;
use App\Services\Sms\SmsGatewayResolver;
use App\Services\Sms\SmsProviderSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Cache::flush();
});

it('falls back to config when no SMS override is set, and prefers the DB override when set', function (): void {
    config(['services.arkesel.sender_id' => 'EnvSender']);
    $settings = app(SmsProviderSettings::class);

    expect($settings->arkeselSenderId())->toBe('EnvSender');
    expect($settings->source('sms.arkesel.sender_id'))->toBe('env');

    $settings->setPlain('sms.arkesel.sender_id', 'DbSender');
    Cache::flush();

    expect($settings->arkeselSenderId())->toBe('DbSender');
    expect($settings->source('sms.arkesel.sender_id'))->toBe('database');
});

it('stores SMS secrets encrypted at rest and round-trips them', function (): void {
    $settings = app(SmsProviderSettings::class);
    $settings->setSecret('sms.arkesel.api_key', 'super-secret-key');
    Cache::flush();

    expect($settings->arkeselApiKey())->toBe('super-secret-key');

    $raw = SystemSetting::query()->find('sms.arkesel.api_key')?->value;
    expect($raw)->toBeString();
    expect($raw)->not->toBe('super-secret-key');
});

it('builds an SMS gateway using the DB-overridden sender id + key', function (): void {
    $settings = app(SmsProviderSettings::class);
    $settings->setPlain('sms.arkesel.sender_id', 'Overridden');
    $settings->setSecret('sms.arkesel.api_key', 'overridden-key');
    Cache::flush();

    $gateway = app(SmsGatewayResolver::class)->resolve('arkesel');
    expect($gateway)->toBeInstanceOf(ArkeselSmsGateway::class);

    $ref = new ReflectionObject($gateway);
    expect($ref->getProperty('senderId')->getValue($gateway))->toBe('Overridden');
    expect($ref->getProperty('apiKey')->getValue($gateway))->toBe('overridden-key');
});

it('resolves mail credentials with DB override + config fallback', function (): void {
    config(['services.resend.from_name' => 'EnvName']);
    $mail = app(MailProviderSettings::class);

    expect($mail->fromName())->toBe('EnvName');

    $mail->setApiKey('re_test_key');
    Cache::flush();
    expect($mail->apiKey())->toBe('re_test_key');
    expect(SystemSetting::query()->find('mail.resend.api_key')?->value)->not->toBe('re_test_key');
});

it('defaults retention to config, honours the override, and clamps to a 1-day minimum', function (): void {
    config(['messaging.retention_days' => 30]);
    $retention = app(MessagingRetentionSettings::class);

    expect($retention->days())->toBe(30);

    $retention->setDays(7);
    Cache::flush();
    expect($retention->days())->toBe(7);

    $retention->setDays(0);
    Cache::flush();
    expect($retention->days())->toBe(1);
});
