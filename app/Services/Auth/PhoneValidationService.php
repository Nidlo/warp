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
     * Normalize phone to international format.
     */
    public static function normalize(string $phone): string
    {
        $phone = self::clean($phone);

        // Ghana local format
        if (str_starts_with($phone, '0') && strlen($phone) === 10) {
            $phone = '+233'.substr($phone, 1);
        }

        // Missing + prefix
        if (! str_starts_with($phone, '+') && ctype_digit($phone)) {
            $phone = '+'.$phone;
        }

        return $phone;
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
        return Cache::remember('active_countries', 300, function () {
            return Country::where('is_active', true)
                ->select(['iso2', 'phone_code', 'phone_digits', 'phone_starts_with_zero'])
                ->get();
        });
    }
}
