<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\Country;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\File;

class CountrySeeder extends Seeder
{
    /**
     * Active countries with phone validation metadata.
     * These are the countries where the platform is accessible.
     */
    private const ACTIVE_COUNTRIES = [
        'GH' => ['phone_digits' => 10, 'phone_starts_with_zero' => true, 'phone_placeholder' => '024 123 4567', 'sort_order' => 1],
        'NG' => ['phone_digits' => 11, 'phone_starts_with_zero' => true, 'phone_placeholder' => '0901 234 5678', 'sort_order' => 2],
        'CI' => ['phone_digits' => 10, 'phone_starts_with_zero' => false, 'phone_placeholder' => '90 12 34 56', 'sort_order' => 3],
        'TG' => ['phone_digits' => 8, 'phone_starts_with_zero' => false, 'phone_placeholder' => '90 12 34 56', 'sort_order' => 4],
        'BF' => ['phone_digits' => 8, 'phone_starts_with_zero' => false, 'phone_placeholder' => '70 12 34 56', 'sort_order' => 5],
    ];

    public function run(): void
    {
        $this->command->info('Importing countries from data file...');

        $path = database_path('data/countries.json');

        if (! File::exists($path)) {
            $this->command->error('Countries data file not found at: '.$path);

            return;
        }

        /** @var array<int, array<string, mixed>> $countries */
        $countries = json_decode(File::get($path), true);

        $existing = Country::query()->pluck('iso2');
        $newCountries = collect($countries)->filter(
            fn (array $country) => ! $existing->contains($country['iso2'])
        );

        if ($newCountries->isEmpty()) {
            $this->command->info('All countries already imported. Updating active status...');
            $this->setActiveCountries();

            return;
        }

        $this->command->info("Importing {$newCountries->count()} new countries...");

        $this->command->withProgressBar($newCountries, function (array $country): void {
            $iso2 = $country['iso2'];
            $activeConfig = self::ACTIVE_COUNTRIES[$iso2] ?? null;

            Country::create([
                'name' => $country['name'],
                'iso2' => $iso2,
                'iso3' => $country['iso3'],
                'phone_code' => $this->cleanPhoneCode($country['phone_code']),
                'capital' => $country['capital'] ?: null,
                'currency' => $country['currency'] ?: null,
                'currency_name' => $country['currency_name'] ?: null,
                'currency_symbol' => $country['currency_symbol'] ?: null,
                'native' => $country['native'] ?: null,
                'region' => $country['region'] ?: null,
                'subregion' => $country['subregion'] ?: null,
                'emoji' => $country['emoji'] ?: null,
                'latitude' => ! empty($country['latitude']) ? (float) $country['latitude'] : null,
                'longitude' => ! empty($country['longitude']) ? (float) $country['longitude'] : null,
                'is_active' => $activeConfig !== null,
                'sort_order' => $activeConfig['sort_order'] ?? 999,
                'phone_digits' => $activeConfig['phone_digits'] ?? null,
                'phone_starts_with_zero' => $activeConfig['phone_starts_with_zero'] ?? false,
                'phone_placeholder' => $activeConfig['phone_placeholder'] ?? null,
            ]);
        });

        $this->command->line('');
        $this->command->info('Countries imported successfully!');
    }

    /**
     * Clean raw phone_code from JSON data into a simple dial code.
     * Examples: "+1-809 and 1-829" → "1", "+358-18" → "358", "+233" → "233"
     */
    private function cleanPhoneCode(string $raw): string
    {
        // Strip leading +
        $code = ltrim($raw, '+');

        // Take only the part before " and " (e.g., "1-809 and 1-829" → "1-809")
        if (str_contains($code, ' and ')) {
            $code = explode(' and ', $code)[0];
        }

        // Take only the base dial code before any dash (e.g., "1-809" → "1", "358-18" → "358")
        if (str_contains($code, '-')) {
            $code = explode('-', $code)[0];
        }

        return trim($code);
    }

    private function setActiveCountries(): void
    {
        // Deactivate all first
        Country::query()->update(['is_active' => false]);

        // Activate configured countries
        foreach (self::ACTIVE_COUNTRIES as $iso2 => $config) {
            Country::where('iso2', $iso2)->update([
                'is_active' => true,
                'sort_order' => $config['sort_order'],
                'phone_digits' => $config['phone_digits'],
                'phone_starts_with_zero' => $config['phone_starts_with_zero'],
                'phone_placeholder' => $config['phone_placeholder'],
            ]);
        }
    }
}
