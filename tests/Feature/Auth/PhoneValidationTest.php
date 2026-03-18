<?php

declare(strict_types=1);

use App\Models\Country;
use App\Services\Auth\PhoneValidationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;

uses(RefreshDatabase::class);

beforeEach(function () {
    Cache::forget('active_countries');

    Country::create([
        'name' => 'Ghana',
        'iso2' => 'GH',
        'iso3' => 'GHA',
        'phone_code' => '233',
        'is_active' => true,
        'phone_digits' => 10,
        'phone_starts_with_zero' => true,
    ]);

    Country::create([
        'name' => 'Nigeria',
        'iso2' => 'NG',
        'iso3' => 'NGA',
        'phone_code' => '234',
        'is_active' => true,
        'phone_digits' => 11,
        'phone_starts_with_zero' => true,
    ]);

    Country::create([
        'name' => 'United States',
        'iso2' => 'US',
        'iso3' => 'USA',
        'phone_code' => '1',
        'is_active' => false,
        'phone_digits' => 10,
        'phone_starts_with_zero' => false,
    ]);
});

it('validates a valid Ghana phone number', function () {
    $service = app(PhoneValidationService::class);
    expect($service->isValid('+233241234567'))->toBeTrue();
});

it('validates a valid Nigeria phone number', function () {
    $service = app(PhoneValidationService::class);
    expect($service->isValid('+2349012345678'))->toBeTrue();
});

it('rejects phone from inactive country', function () {
    $service = app(PhoneValidationService::class);
    expect($service->isValid('+12025551234'))->toBeFalse();
});

it('rejects invalid phone number format', function () {
    $service = app(PhoneValidationService::class);
    expect($service->isValid('12345'))->toBeFalse();
    expect($service->isValid(''))->toBeFalse();
});

it('detects country from phone prefix', function () {
    $service = app(PhoneValidationService::class);
    expect($service->detectCountry('+233241234567'))->toBe('GH');
    expect($service->detectCountry('+2349012345678'))->toBe('NG');
});

it('normalizes local number to international format', function () {
    $normalized = PhoneValidationService::normalize('0241234567');
    expect($normalized)->toBe('+233241234567');
});

it('normalizes already international number', function () {
    $normalized = PhoneValidationService::normalize('+233241234567');
    expect($normalized)->toBe('+233241234567');
});

it('caches active countries', function () {
    $service = app(PhoneValidationService::class);

    // First call loads from DB
    $service->isValid('+233241234567');

    // Should be cached now
    expect(Cache::has('active_countries'))->toBeTrue();
});
