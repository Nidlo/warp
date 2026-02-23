<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\City;
use Illuminate\Database\Seeder;

class CitySeeder extends Seeder
{
    public function run(): void
    {
        $ghanaCities = [
            'Accra',
            'Kumasi',
            'Takoradi',
            'Cape Coast',
            'Tamale',
            'Tema',
            'Ho',
            'Sunyani',
            'Koforidua',
            'Wa',
        ];

        foreach ($ghanaCities as $name) {
            City::firstOrCreate(
                ['name' => $name, 'country_code' => 'GH'],
                ['is_default' => true],
            );
        }
    }
}
