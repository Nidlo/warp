<?php

declare(strict_types=1);

namespace App\Services\Auth;

use App\Models\Country;
use Illuminate\Support\Facades\Cache;

class PhoneValidationService
{
    /**
     * Validate a phone number against active countries in the database.
     * Accepts international format (+{dial_code}{local_digits}) or Ghana local format (0XXXXXXXXX).
     */
    public function isValid(string $phone): bool
    {
        $phone = self::clean($phone);

        // Legacy Ghana local format (0XXXXXXXXX)
        if (str_starts_with($phone, '0') && strlen($phone) === 10) {
            return $this->isCountryActive('GH');
        }

        // Must start with +
        if (! str_starts_with($phone, '+')) {
            return false;
        }

        $countries = $this->getActiveCountries();

        foreach ($countries as $country) {
            $dialCode = '+'.$country->phone_code;

            if (str_starts_with($phone, $dialCode)) {
                $localPart = substr($phone, strlen($dialCode));

                // Expected local digits = total digits minus leading zero (if applicable)
                $expectedLocal = $country->phone_starts_with_zero
                    ? $country->phone_digits - 1
                    : $country->phone_digits;

                if (strlen($localPart) === $expectedLocal && ctype_digit($localPart)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Detect ISO2 country code from a phone number.
     */
    public function detectCountry(string $phone): string
    {
        $phone = self::clean($phone);

        if (str_starts_with($phone, '0') && strlen($phone) === 10) {
            return 'GH';
        }

        $countries = $this->getActiveCountries();

        // Sort by phone_code length descending to match longest prefix first
        $sorted = $countries->sortByDesc(fn (Country $c) => strlen($c->phone_code));

        foreach ($sorted as $country) {
            $dialCode = '+'.$country->phone_code;

            if (str_starts_with($phone, $dialCode)) {
                return $country->iso2;
            }
        }

        return 'GH'; // Default fallback
    }

    /**
     * Normalize a phone number to E.164 (+{cc}{local}).
     *
     * `$countryIso2` disambiguates a bare local number. Without it we
     * cannot tell a Ghanaian `24XXXXXXXX` from a Nigerian one, so a
     * country-less bare local previously became garbage like
     * `+24XXXXXXXX` that never matched `users.phone` - the silent
     * non-linking orphan bug. With a country we prefix the right dial
     * code (stripping a leading zero where that country writes one).
     */
    public static function normalize(string $phone, ?string $countryIso2 = null): string
    {
        $phone = self::clean($phone);

        if ($phone === '') {
            return $phone;
        }

        // Already international.
        if (str_starts_with($phone, '+')) {
            return $phone;
        }

        // Ghana legacy local format (0XXXXXXXXX).
        if (str_starts_with($phone, '0') && strlen($phone) === 10) {
            return '+233'.substr($phone, 1);
        }

        if (! ctype_digit($phone)) {
            return $phone;
        }

        // Bare digits with an explicit country context: prefix that
        // country's dial code.
        if ($countryIso2 !== null) {
            $country = self::activeCountriesStatic()
                ->first(fn (Country $c) => $c->iso2 === $countryIso2);

            if ($country !== null) {
                $local = ($country->phone_starts_with_zero && str_starts_with($phone, '0'))
                    ? substr($phone, 1)
                    : $phone;

                return '+'.$country->phone_code.$local;
            }
        }

        // Legacy fallback: assume the digits are already {cc}{local}
        // (e.g. 233241234567). Callers that need linking should pass a
        // country and validate with isValid() before trusting this.
        return '+'.$phone;
    }

    private static function clean(string $phone): string
    {
        return preg_replace('/[\s\-()]/', '', $phone) ?? $phone;
    }

    private function isCountryActive(string $iso2): bool
    {
        return $this->getActiveCountries()->contains(fn (Country $c) => $c->iso2 === $iso2);
    }

    /**
     * @return \Illuminate\Database\Eloquent\Collection<int, Country>
     */
    private function getActiveCountries(): \Illuminate\Database\Eloquent\Collection
    {
        return self::activeCountriesStatic();
    }

    /**
     * Single cached source for active countries, callable from the
     * static `normalize()` as well as the instance methods.
     *
     * @return \Illuminate\Database\Eloquent\Collection<int, Country>
     */
    private static function activeCountriesStatic(): \Illuminate\Database\Eloquent\Collection
    {
        return Cache::remember('active_countries', 300, function () {
            return Country::where('is_active', true)
                ->select(['iso2', 'phone_code', 'phone_digits', 'phone_starts_with_zero'])
                ->get();
        });
    }
}
