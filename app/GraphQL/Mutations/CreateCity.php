<?php

declare(strict_types=1);

namespace App\GraphQL\Mutations;

use App\Models\City;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final readonly class CreateCity
{
    /**
     * @param  array{name: string, countryCode: string}  $args
     */
    public function __invoke(mixed $root, array $args): City
    {
        $name = trim($args['name']);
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

        return City::firstOrCreate(
            [
                'name' => $name,
                'country_code' => $countryCode,
            ],
            [
                'is_default' => false,
            ]
        );
    }
}
