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

// --- Country-aware normalisation (the "no country code" linking bug) ---

it('normalizes a bare Ghana local number (no leading zero) using country context', function () {
    // The exact failure: designer types 241234567 with no +233 and no 0.
    // Without country context this used to become "+241234567" - garbage
    // that never matched a real users.phone, so the order never linked.
    $normalized = PhoneValidationService::normalize('241234567', 'GH');
    expect($normalized)->toBe('+233241234567');
});

it('strips the leading zero when prefixing a country dial code', function () {
    // A real Nigerian local number is 11 digits (08012345678). It does
    // NOT collide with the 10-digit Ghana-legacy guard, so country
    // context applies and the leading zero is stripped.
    $normalized = PhoneValidationService::normalize('08012345678', 'NG');
    expect($normalized)->toBe('+2348012345678');
});

it('Ghana-legacy 10-digit 0XXXXXXXXX wins over a conflicting country arg', function () {
    // Documented precedence: a 10-digit leading-zero number is treated
    // as the GH legacy form even if some other country is passed.
    expect(PhoneValidationService::normalize('0241234567', 'NG'))
        ->toBe('+233241234567');
});

it('still normalizes Ghana legacy 0XXXXXXXXX without a country arg', function () {
    expect(PhoneValidationService::normalize('0241234567'))->toBe('+233241234567');
});

it('leaves an already-international number untouched even with a country arg', function () {
    expect(PhoneValidationService::normalize('+2349012345678', 'GH'))
        ->toBe('+2349012345678');
});

it('returns empty string for empty input', function () {
    expect(PhoneValidationService::normalize(''))->toBe('');
    expect(PhoneValidationService::normalize('   '))->toBe('');
});

it('the country-less fallback is rejected by isValid (no silent orphan)', function () {
    // Bare local, no country context -> legacy "+digits" fallback.
    $service = app(PhoneValidationService::class);
    $normalized = PhoneValidationService::normalize('241234567');
    expect($normalized)->toBe('+241234567');
    // ...but isValid rejects it, which is what CreateInternalOrder uses
    // to refuse the order instead of parking a dead phone.
    expect($service->isValid($normalized))->toBeFalse();
});
