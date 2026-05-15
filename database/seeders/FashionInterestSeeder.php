<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\FashionInterest;
use Illuminate\Database\Seeder;
use Illuminate\Support\Str;

class FashionInterestSeeder extends Seeder
{
    public function run(): void
    {
        $interests = [
            // Style categories
            ['name' => 'Casual Wear', 'category' => 'style'],
            ['name' => 'Formal Wear', 'category' => 'style'],
            ['name' => 'Business/Corporate', 'category' => 'style'],
            ['name' => 'Streetwear', 'category' => 'style'],
            ['name' => 'Vintage/Retro', 'category' => 'style'],
            ['name' => 'Minimalist', 'category' => 'style'],
            ['name' => 'Bohemian', 'category' => 'style'],
            ['name' => 'Athleisure', 'category' => 'style'],

            // Occasion categories
            ['name' => 'Wedding Outfits', 'category' => 'occasion'],
            ['name' => 'Party/Event Wear', 'category' => 'occasion'],
            ['name' => 'Religious/Church Wear', 'category' => 'occasion'],
            ['name' => 'Funeral/Memorial Wear', 'category' => 'occasion'],
            ['name' => 'Graduation Outfits', 'category' => 'occasion'],
            ['name' => 'Date Night', 'category' => 'occasion'],

            // Cultural categories
            ['name' => 'Traditional African', 'category' => 'culture'],
            ['name' => 'Kente Styles', 'category' => 'culture'],
            ['name' => 'Ankara/African Print', 'category' => 'culture'],
            ['name' => 'Agbada/Grand Boubou', 'category' => 'culture'],
            ['name' => 'Kaba and Slit', 'category' => 'culture'],
            ['name' => 'Western Fashion', 'category' => 'culture'],
            ['name' => 'Fusion (African-Western)', 'category' => 'culture'],

            // Fabric preferences
            ['name' => 'Cotton', 'category' => 'fabric'],
            ['name' => 'Silk', 'category' => 'fabric'],
            ['name' => 'Lace', 'category' => 'fabric'],
            ['name' => 'Denim', 'category' => 'fabric'],
            ['name' => 'Linen', 'category' => 'fabric'],
            ['name' => 'Velvet', 'category' => 'fabric'],
            ['name' => 'Chiffon', 'category' => 'fabric'],
        ];

        // updateOrCreate so category re-classification or is_default flips
        // propagate on re-seed. Name (the unique key) stays stable; if an
        // entry's name changes, treat that as "add new entry + the old one
        // becomes orphan data" - the seeder won't rename rows by primary key.
        foreach ($interests as $interest) {
            FashionInterest::updateOrCreate(
                ['name' => $interest['name']],
                [
                    'slug' => Str::slug($interest['name']),
                    'category' => $interest['category'],
                    'is_default' => true,
                ]
            );
        }
    }
}
