<?php

declare(strict_types=1);

use App\Enums\MessageStatus;
use App\Models\SystemSetting;
use App\Services\Messaging\OutboundMessageLogger;
use App\Services\Sms\NullSmsGateway;
use App\Services\Sms\SmsGateway;
use App\Services\Sms\SmsGatewayResolver;
use App\Services\Sms\SmsSendResult;
use App\Services\Sms\SmsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;

uses(RefreshDatabase::class);

beforeEach(function () {
    Cache::flush();
});

/**
 * Inline fake SmsGateway. Anonymous-class instead of named-class so the
 * test file stays PSR-4 compliant (named classes under tests/ have to
 * sit in the `Tests\Feature` namespace, but inline fakes don't justify
 * the separate file required for that).
 */
function fakeSmsGateway(bool $succeeds): object
{
    return new class($succeeds) implements SmsGateway
    {
        public bool $called = false;

        public function __construct(public readonly bool $succeeds) {}

        public function send(string $phone, string $message): SmsSendResult
        {
            $this->called = true;

            return new SmsSendResult(
                success: $this->succeeds,
                provider: 'fake',
                senderId: 'Nidlo',
                messageId: $this->succeeds ? 'fake-id' : null,
                error: $this->succeeds ? null : 'fake failure',
            );
        }

        public function checkStatus(string $providerMessageId): MessageStatus
        {
            return MessageStatus::Unknown;
        }
    };
}

function smsServiceWith(object $primary, object $failover): SmsService
{
    return new SmsService($primary, $failover, app(OutboundMessageLogger::class));
}

it('does not call failover when primary succeeds', function () {
    $primary = fakeSmsGateway(succeeds: true);
    $failover = fakeSmsGateway(succeeds: true);

    $service = smsServiceWith($primary, $failover);

    expect($service->send('+233241234567', 'hi'))->toBeTrue();
    expect($primary->called)->toBeTrue();
    expect($failover->called)->toBeFalse();
});

it('falls through to failover when primary fails', function () {
    $primary = fakeSmsGateway(succeeds: false);
    $failover = fakeSmsGateway(succeeds: true);

    $service = smsServiceWith($primary, $failover);

    expect($service->send('+233241234567', 'hi'))->toBeTrue();
    expect($primary->called)->toBeTrue();
    expect($failover->called)->toBeTrue();
});

it('returns false when both gateways fail', function () {
    $primary = fakeSmsGateway(succeeds: false);
    $failover = fakeSmsGateway(succeeds: false);

    $service = smsServiceWith($primary, $failover);

    expect($service->send('+233241234567', 'hi'))->toBeFalse();
    expect($primary->called)->toBeTrue();
    expect($failover->called)->toBeTrue();
});

it('resolves a NullSmsGateway when failover is "none"', function () {
    $gateway = app(SmsGatewayResolver::class)->resolve('none');

    expect($gateway)->toBeInstanceOf(NullSmsGateway::class);
    expect($gateway->send('+233241234567', 'anything')->success)->toBeFalse();
});

it('throws on an unknown gateway name', function () {
    app(SmsGatewayResolver::class)->resolve('signal-via-pigeon');
})->throws(InvalidArgumentException::class);

it('SmsServiceProvider wires the pair listed in SystemSetting', function () {
    SystemSetting::put('sms.primary', 'moolre');
    SystemSetting::put('sms.failover', 'none');

    // Drop the cached singleton so the provider re-reads SystemSetting.
    app()->forgetInstance(SmsService::class);

    $service = app(SmsService::class);

    $ref = new ReflectionObject($service);
    $primaryProp = $ref->getProperty('primary');
    $failoverProp = $ref->getProperty('failover');

    expect($primaryProp->getValue($service))->toBeInstanceOf(\App\Services\Sms\MoolreSmsGateway::class);
    expect($failoverProp->getValue($service))->toBeInstanceOf(NullSmsGateway::class);
});

it('SmsServiceProvider falls back to Arkesel + Hubtel when SystemSetting is empty', function () {
    // No rows in SystemSetting.
    app()->forgetInstance(SmsService::class);

    $service = app(SmsService::class);

    $ref = new ReflectionObject($service);
    $primaryProp = $ref->getProperty('primary');
    $failoverProp = $ref->getProperty('failover');

    expect($primaryProp->getValue($service))->toBeInstanceOf(\App\Services\Sms\ArkeselSmsGateway::class);
    expect($failoverProp->getValue($service))->toBeInstanceOf(\App\Services\Sms\HubtelSmsGateway::class);
});
