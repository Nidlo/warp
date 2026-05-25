<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\PaymentSurchargeRate;
use Illuminate\Database\Seeder;

class PaymentSurchargeRateSeeder extends Seeder
{
    public function run(): void
    {
        // Ghana baseline: 2% margin capped at GHS 20. Funds the
        // gateway's 1% withdrawal fee debited from our wallet on
        // payout, leaving ~1% as platform spread on each transaction.
        // To zero the spread (break-even), drop to 100 bps. To widen
        // it, bump 200 → 300 (still inside the 20 GHS cap).
        PaymentSurchargeRate::updateOrCreate(
            ['country_code' => 'GH'],
            [
                'nidlo_margin_bps' => 200,
                'nidlo_margin_cap_pesewas' => 2000,
                'is_active' => true,
            ],
        );
    }
}
