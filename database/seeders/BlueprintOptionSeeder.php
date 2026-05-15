<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\BlueprintGarmentField;
use App\Models\BlueprintOption;
use Illuminate\Database\Seeder;

class BlueprintOptionSeeder extends Seeder
{
    public function run(): void
    {
        $this->seedOptions();
        $this->seedGarmentFields();
    }

    private function seedOptions(): void
    {
        $categories = [
            'garment_type' => [
                'dress' => 'Dress',
                'kaba_and_slit' => 'Kaba & Slit',
                'suit_tuxedo' => 'Suit / Tuxedo',
                'agbada' => 'Agbada',
                'shirt_blouse' => 'Shirt / Blouse',
                'trousers' => 'Trousers',
                'skirt' => 'Skirt',
                'jumpsuit' => 'Jumpsuit',
                'evening_gown' => 'Evening Gown',
            ],
            'occasion' => [
                'everyday' => 'Everyday / Casual',
                'wedding' => 'Wedding',
                'funeral' => 'Funeral',
                'church' => 'Church / Sunday Best',
                'corporate' => 'Corporate / Office',
                'party' => 'Party / Owambe',
                'graduation' => 'Graduation',
            ],
            'neckline' => [
                'round' => 'Round Neck',
                'v_neck' => 'V-Neck',
                'scoop' => 'Scoop Neck',
                'square' => 'Square Neck',
                'boat' => 'Boat / Bateau',
                'sweetheart' => 'Sweetheart',
                'halter' => 'Halter',
                'off_shoulder' => 'Off-Shoulder',
                'collar' => 'Collar',
            ],
            'sleeve_style' => [
                'sleeveless' => 'Sleeveless',
                'cap' => 'Cap Sleeve',
                'short' => 'Short Sleeve',
                'three_quarter' => '3/4 Sleeve',
                'long' => 'Long Sleeve',
                'bell' => 'Bell Sleeve',
                'puff' => 'Puff Sleeve',
                'bishop' => 'Bishop Sleeve',
            ],
            'length' => [
                'mini' => 'Mini (Above Knee)',
                'knee' => 'Knee Length',
                'midi' => 'Midi (Below Knee)',
                'ankle' => 'Ankle Length',
                'floor' => 'Floor Length',
            ],
            'fit' => [
                'fitted' => 'Fitted / Body-Con',
                'semi_fitted' => 'Semi-Fitted',
                'a_line' => 'A-Line',
                'relaxed' => 'Relaxed / Loose',
                'oversized' => 'Oversized',
            ],
            'back_style' => [
                'plain' => 'Plain / Closed',
                'low_back' => 'Low Back',
                'open_back' => 'Open Back',
                'keyhole' => 'Keyhole',
                'lace_up' => 'Lace-Up / Corset',
            ],
            'additional_detail' => [
                'peplum' => 'Peplum',
                'ruffle' => 'Ruffles',
                'pleats' => 'Pleats',
                'embroidery' => 'Embroidery',
                'beading' => 'Beading / Sequins',
                'lace_overlay' => 'Lace Overlay',
                'belt_sash' => 'Belt / Sash',
                'pockets' => 'Pockets',
            ],
            'lapel_style' => [
                'notch' => 'Notch Lapel',
                'peak' => 'Peak Lapel',
                'shawl' => 'Shawl Lapel',
            ],
            'button_count' => [
                'single' => 'Single-Breasted',
                'double' => 'Double-Breasted',
                'mandarin' => 'Mandarin / No Lapel',
            ],
            'trouser_fit' => [
                'slim' => 'Slim Fit',
                'regular' => 'Regular Fit',
                'wide_leg' => 'Wide Leg',
            ],
            'jacket_length' => [
                'short' => 'Short / Cropped',
                'regular' => 'Regular',
                'long' => 'Long / Extended',
            ],
            'fabric_type' => [
                'ankara' => 'Ankara (African Wax Print)',
                'kente' => 'Kente',
                'lace' => 'Lace',
                'satin' => 'Satin',
                'chiffon' => 'Chiffon',
                'cotton' => 'Cotton',
                'linen' => 'Linen',
                'silk' => 'Silk',
                'wool' => 'Wool / Suiting',
            ],
            // Cost-book item type: what the designer is logging. Material is
            // the historical default (backfilled onto pre-existing rows);
            // tool/machine/service/other handle the cases where the cost
            // entry isn't a consumable fabric or trim. Same DB-driven,
            // user-extensible lookup as the rest of this table.
            'item_type' => [
                'material' => 'Material',
                'tool' => 'Tool',
                'machine' => 'Machine',
                'service' => 'Service',
                'other' => 'Other',
            ],
        ];

        // updateOrCreate so label / sort_order edits in the seed list above
        // propagate to existing rows on re-seed. is_active is intentionally
        // left to updateOrCreate too: re-seeding restores the canonical
        // "shipped by default" set. Admin-side soft-deactivation should use
        // a separate column or the admin UI - this seeder is the source of
        // truth for which defaults exist + how they render.
        foreach ($categories as $category => $options) {
            $sortOrder = 0;
            foreach ($options as $value => $label) {
                BlueprintOption::updateOrCreate(
                    ['category' => $category, 'value' => $value],
                    [
                        'label' => $label,
                        'is_active' => true,
                        'sort_order' => $sortOrder++,
                    ],
                );
            }
        }
    }

    private function seedGarmentFields(): void
    {
        // Maps which design field groups apply to each garment type
        $garmentFields = [
            'dress' => ['neckline', 'sleeve_style', 'length', 'fit', 'back_style', 'additional_detail'],
            'kaba_and_slit' => ['neckline', 'sleeve_style', 'length', 'fit', 'back_style', 'additional_detail'],
            'evening_gown' => ['neckline', 'sleeve_style', 'length', 'fit', 'back_style', 'additional_detail'],
            'suit_tuxedo' => ['lapel_style', 'button_count', 'trouser_fit', 'jacket_length', 'additional_detail'],
            'agbada' => ['neckline', 'sleeve_style', 'length', 'fit', 'additional_detail'],
            'shirt_blouse' => ['neckline', 'sleeve_style', 'fit', 'additional_detail'],
            'trousers' => ['trouser_fit', 'length', 'additional_detail'],
            'skirt' => ['length', 'fit', 'additional_detail'],
            'jumpsuit' => ['neckline', 'sleeve_style', 'length', 'fit', 'back_style', 'additional_detail'],
        ];

        foreach ($garmentFields as $garmentType => $fieldGroups) {
            $sortOrder = 0;
            foreach ($fieldGroups as $fieldGroup) {
                BlueprintGarmentField::updateOrCreate(
                    ['garment_type' => $garmentType, 'field_group' => $fieldGroup],
                    ['sort_order' => $sortOrder++],
                );
            }
        }
    }
}
