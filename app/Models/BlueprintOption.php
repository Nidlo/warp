<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BlueprintOption extends Model
{
    use HasFactory, HasUuids;

    protected $fillable = [
        'category',
        'value',
        'label',
        'is_active',
        'is_default',
        'is_pending',
        'created_by_user_id',
        'sort_order',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'is_default' => 'boolean',
            'is_pending' => 'boolean',
            'sort_order' => 'integer',
        ];
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    /**
     * Scope to only active options.
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    /**
     * Public-lookup scope — active AND not awaiting admin approval. User-
     * suggested entries land as is_pending=true so the public dropdowns
     * stay clean; admin can edit/approve via Filament before exposure.
     * (BE-NIDLO-LOOKUP-08 — same gate as Specialization/City lookups.)
     */
    public function scopeApproved(Builder $query): Builder
    {
        return $query->where('is_active', true)->where('is_pending', false);
    }

    /**
     * Scope to a specific category.
     */
    public function scopeCategory(Builder $query, string $category): Builder
    {
        return $query->where('category', $category);
    }

    /**
     * Scope ordered by sort_order then label.
     */
    public function scopeOrdered(Builder $query): Builder
    {
        return $query->orderBy('sort_order')->orderBy('label');
    }
}
