<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DesignerPaymentSurchargeRate extends Model
{
    use HasUuids;

    protected $fillable = [
        'designer_id',
        'nidlo_margin_bps',
        'nidlo_margin_cap_pesewas',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'nidlo_margin_bps' => 'integer',
            'nidlo_margin_cap_pesewas' => 'integer',
        ];
    }

    public function designer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'designer_id');
    }
}
