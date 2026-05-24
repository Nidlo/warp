<?php

declare(strict_types=1);

use App\Models\SystemSetting;
use App\Services\Sms\NullSmsGateway;
use App\Services\Sms\SmsGateway;
use App\Services\Sms\SmsGatewayResolver;
use App\Services\Sms\SmsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;

uses(RefreshDatabase::class);

beforeEach(function () {
    Cache::flush();
});

class FakePrimaryGateway implements SmsGateway
{
    public bool $called = false;

    public function __construct(public readonly bool $succeeds = true) {}

    public function send(string $phone, string $message): bool
    {
        $this->called = true;

        return $this->succeeds;
    }
}

class FakeFailoverGateway implements SmsGateway
{
    public bool $called = false;

    public function __construct(public readonly bool $succeeds = true) {}

    public function send(string $phone, string $message): bool
    {
        $this->called = true;

        return $this->succeeds;
    }
}

it('does not call failover when primary succeeds', function () {
    $primary = new FakePrimaryGateway(succeeds: true);
    $failover = new FakeFailoverGateway(succeeds: true);

    $service = new SmsService(primary: $primary, failover: $failover);

    expect($service->send('+233241234567', 'hi'))->toBeTrue();
    expect($primary->called)->toBeTrue();
    expect($failover->called)->toBeFalse();
});

it('falls through to failover when primary fails', function () {
    $primary = new FakePrimaryGateway(succeeds: false);
    $failover = new FakeFailoverGateway(succeeds: true);

    $service = new SmsService(primary: $primary, failover: $failover);

    expect($service->send('+233241234567', 'hi'))->toBeTrue();
    expect($primary->called)->toBeTrue();
    expect($failover->called)->toBeTrue();
});

it('returns false when both gateways fail', function () {
    $primary = new FakePrimaryGateway(succeeds: false);
    $failover = new FakeFailoverGateway(succeeds: false);

    $service = new SmsService(primary: $primary, failover: $failover);

    expect($service->send('+233241234567', 'hi'))->toBeFalse();
    expect($primary->called)->toBeTrue();
    expect($failover->called)->toBeTrue();
});

it('resolves a NullSmsGateway when failover is "none"', function () {
    $gateway = app(SmsGatewayResolver::class)->resolve('none');

    expect($gateway)->toBeInstanceOf(NullSmsGateway::class);
    expect($gateway->send('+233241234567', 'anything'))->toBeFalse();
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
    $primaryProp->setAccessible(true);
    $failoverProp = $ref->getProperty('failover');
    $failoverProp->setAccessible(true);

    expect($primaryProp->getValue($service))->toBeInstanceOf(\App\Services\Sms\MoolreSmsGateway::class);
    expect($failoverProp->getValue($service))->toBeInstanceOf(NullSmsGateway::class);
});

it('SmsServiceProvider falls back to Arkesel + Hubtel when SystemSetting is empty', function () {
    // No rows in SystemSetting.
    app()->forgetInstance(SmsService::class);

    $service = app(SmsService::class);

    $ref = new ReflectionObject($service);
    $primaryProp = $ref->getProperty('primary');
    $primaryProp->setAccessible(true);
    $failoverProp = $ref->getProperty('failover');
    $failoverProp->setAccessible(true);

    expect($primaryProp->getValue($service))->toBeInstanceOf(\App\Services\Sms\ArkeselSmsGateway::class);
    expect($failoverProp->getValue($service))->toBeInstanceOf(\App\Services\Sms\HubtelSmsGateway::class);
});
