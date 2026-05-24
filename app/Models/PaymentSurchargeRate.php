<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class PaymentSurchargeRate extends Model
{
    use HasUuids;

    protected $fillable = [
        'country_code',
        'nidlo_margin_bps',
        'nidlo_margin_cap_pesewas',
        'is_active',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'nidlo_margin_bps' => 'integer',
            'nidlo_margin_cap_pesewas' => 'integer',
            'is_active' => 'boolean',
        ];
    }
}
