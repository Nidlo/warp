<?php

declare(strict_types=1);

namespace App\Models;

use App\Observers\CountryObserver;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

#[ObservedBy([CountryObserver::class])]
class Country extends Model
{
    use HasFactory, HasUuids;

    protected $fillable = [
        'name',
        'iso2',
        'iso3',
        'phone_code',
        'capital',
        'currency',
        'currency_name',
        'currency_symbol',
        'native',
        'region',
        'subregion',
        'emoji',
        'latitude',
        'longitude',
        'is_active',
        'metadata',
        'sort_order',
        'phone_digits',
        'phone_starts_with_zero',
        'phone_placeholder',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'metadata' => 'array',
            'phone_starts_with_zero' => 'boolean',
            'phone_digits' => 'integer',
            'sort_order' => 'integer',
            'latitude' => 'decimal:8',
            'longitude' => 'decimal:8',
        ];
    }

    /**
     * Scope: only countries enabled for the platform.
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }
}
