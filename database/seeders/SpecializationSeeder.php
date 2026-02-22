<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\Specialization;
use Illuminate\Database\Seeder;
use Illuminate\Support\Str;

class SpecializationSeeder extends Seeder
{
    public function run(): void
    {
        $quickFilters = [
            'Kaba and Slit',
            'Wedding Dress',
            'Suit/Tuxedo',
            'Ankara Styles',
            'Alterations/Repairs',
            'Traditional/Kente',
            "Children's Clothing",
        ];

        $specializations = [
            'Kaba and Slit',
            'Agbada',
            'Wedding Dress',
            'Suit/Tuxedo',
            'Casual Wear',
            "Children's Clothing",
            'School Uniforms',
            'Corporate Wear',
            'Traditional/Kente',
            'Ankara Styles',
            'Evening Gown',
            'Jumpsuit',
            'Shirt/Blouse',
            'Trousers/Skirt',
            'Funeral Cloth',
            'Church/Choir Uniforms',
            'Athleisure',
            'Alterations/Repairs',
        ];

        foreach ($specializations as $name) {
            Specialization::firstOrCreate(
                ['name' => $name],
                [
                    'slug' => Str::slug($name),
                    'is_default' => true,
                    'is_quick_filter' => in_array($name, $quickFilters, true),
                ],
            );
        }
    }
}
