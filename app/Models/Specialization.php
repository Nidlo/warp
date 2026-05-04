<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Specialization extends Model
{
    use HasFactory, HasUuids;

    protected $fillable = [
        'name',
        'slug',
        'is_default',
        'is_quick_filter',
        'is_pending',
    ];

    protected function casts(): array
    {
        return [
            'is_default' => 'boolean',
            'is_quick_filter' => 'boolean',
            'is_pending' => 'boolean',
        ];
    }

    /**
     * Visible-everywhere scope: hide pending values from default lookups
     * until an admin approves them. (BE-NIDLO-LOOKUP-08)
     */
    public function scopeApproved(\Illuminate\Database\Eloquent\Builder $query): \Illuminate\Database\Eloquent\Builder
    {
        return $query->where('is_pending', false);
    }
}
