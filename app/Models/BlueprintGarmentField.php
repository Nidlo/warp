<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class BlueprintGarmentField extends Model
{
    use HasUuids;

    protected $fillable = [
        'garment_type',
        'field_group',
        'sort_order',
    ];

    protected function casts(): array
    {
        return [
            'sort_order' => 'integer',
        ];
    }

    /**
     * Scope to a specific garment type.
     */
    public function scopeForGarment(Builder $query, string $garmentType): Builder
    {
        return $query->where('garment_type', $garmentType)->orderBy('sort_order');
    }
}
