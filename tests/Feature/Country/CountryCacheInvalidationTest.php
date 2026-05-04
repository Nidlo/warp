<?php

declare(strict_types=1);

use App\Models\Country;
use App\Services\Auth\PhoneValidationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;

uses(RefreshDatabase::class);

beforeEach(function () {
    Cache::forget('active_countries');
});

function makeCountry(string $iso2, bool $active, string $phoneCode = '999'): Country
{
    return Country::create([
        'name' => $iso2,
        'iso2' => $iso2,
        'iso3' => str_pad($iso2, 3, 'X'),
        'phone_code' => $phoneCode,
        'is_active' => $active,
        'phone_digits' => 10,
        'phone_starts_with_zero' => true,
    ]);
}

/**
 * Warm the active-countries cache by calling something that depends on it.
 */
function warmActiveCountriesCache(): void
{
    app(PhoneValidationService::class)->isValid('+999000');
}

it('flips a country active and the cache is busted (BE-COUNTRY-04)', function () {
    $country = makeCountry('ZZ', false);
    warmActiveCountriesCache();
    expect(Cache::has('active_countries'))->toBeTrue();

    $country->update(['is_active' => true]);

    // Without the observer, the cache would still hold the old (empty)
    // collection for up to 5 minutes. The observer-driven `forget` means
    // the next read repopulates from DB.
    expect(Cache::has('active_countries'))->toBeFalse();
});

it('flips a country inactive and the cache is busted', function () {
    $country = makeCountry('YY', true);
    warmActiveCountriesCache();

    $country->update(['is_active' => false]);
    expect(Cache::has('active_countries'))->toBeFalse();
});

it('busts the cache on delete too', function () {
    $country = makeCountry('XX', true);
    warmActiveCountriesCache();

    $country->delete();
    expect(Cache::has('active_countries'))->toBeFalse();
});

it('busts the cache on insert (newly seeded country)', function () {
    warmActiveCountriesCache();
    expect(Cache::has('active_countries'))->toBeTrue();

    makeCountry('WW', true);
    expect(Cache::has('active_countries'))->toBeFalse();
});

it('non-is_active edits also bust the cache (cheap to over-invalidate)', function () {
    $country = makeCountry('VV', true);
    warmActiveCountriesCache();

    // Renaming a country is rare enough that re-warming is fine; we don't
    // want to maintain a column-level dirty check here.
    $country->update(['name' => 'Vavavoom']);
    expect(Cache::has('active_countries'))->toBeFalse();
});
