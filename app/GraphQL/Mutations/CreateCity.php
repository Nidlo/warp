<?php

declare(strict_types=1);

namespace App\GraphQL\Mutations;

use App\Models\City;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final readonly class CreateCity
{
    /**
     * @param  array{name: string, countryCode: string}  $args
     */
    public function __invoke(mixed $_, array $args): City
    {
        /** @var User $user */
        $user = Auth::user();

        if (! $user->isDesigner()) {
            throw ValidationException::withMessages([
                'authorization' => ['Only designers can add cities.'],
            ]);
        }

        // 2 new cities per user per day to prevent spam
        $rateLimiterKey = 'create-city:'.$user->id;
        if (RateLimiter::tooManyAttempts($rateLimiterKey, maxAttempts: 2)) {
            throw ValidationException::withMessages([
                'name' => ['You can only add 2 cities per day.'],
            ]);
        }
        RateLimiter::hit($rateLimiterKey, decaySeconds: 86400);

        // Normalise whitespace; country code always uppercase
        $name = trim(preg_replace('/\s+/', ' ', $args['name']) ?? $args['name']);
        $countryCode = strtoupper(trim($args['countryCode']));

        if (Str::length($name) < 2 || Str::length($name) > 100) {
            throw ValidationException::withMessages([
                'name' => ['City name must be between 2 and 100 characters.'],
            ]);
        }

        if (Str::length($countryCode) < 2 || Str::length($countryCode) > 5) {
            throw ValidationException::withMessages([
                'countryCode' => ['Country code must be between 2 and 5 characters.'],
            ]);
        }

        // Case-insensitive dedup: "accra", "Accra", "ACCRA" resolve to the same row
        $existing = City::whereRaw('LOWER(name) = LOWER(?)', [$name])
            ->where('country_code', $countryCode)
            ->first();

        if ($existing !== null) {
            return $existing;
        }

        // New user-suggested cities land in the pending bucket — they
        // don't appear in the default location dropdown until an admin
        // approves. (BE-NIDLO-LOOKUP-08)
        return City::create([
            'name' => $name,
            'country_code' => $countryCode,
            'is_default' => false,
            'is_pending' => true,
        ]);
    }
}
