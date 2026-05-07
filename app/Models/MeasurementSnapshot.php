<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MeasurementSnapshot extends Model
{
    use HasUuids;

    protected $fillable = [
        'measurement_id',
        'data_mm',
        'source_kind',
        'notes',
        'recorded_at',
    ];

    protected function casts(): array
    {
        return [
            'data_mm' => 'array',
            'recorded_at' => 'datetime',
        ];
    }

    public function measurement(): BelongsTo
    {
        return $this->belongsTo(Measurement::class);
    }
}
