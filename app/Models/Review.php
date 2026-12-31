<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Review extends Model
{
    use HasFactory, HasUuids;

    protected $fillable = [
        'order_id',
        'reviewer_id',
        'designer_id',
        'rating',
        'comment',
        'photos',
        'designer_response',
        'designer_responded_at',
        'report_count',
        'hidden_at',
        'hide_reason',
    ];

    protected function casts(): array
    {
        return [
            'rating' => 'integer',
            'photos' => 'array',
            'designer_responded_at' => 'datetime',
            'hidden_at' => 'datetime',
            'report_count' => 'integer',
        ];
    }

    /**
     * Visible-to-public scope. Hidden reviews (auto-thresholded or
     * admin-actioned) drop from designer-profile listings until an admin
     * restores or confirms. (BE-NIDLO-REVIEW-07)
     */
    public function scopeVisible(\Illuminate\Database\Eloquent\Builder $query): \Illuminate\Database\Eloquent\Builder
    {
        return $query->whereNull('hidden_at');
    }

    // ── Relationships ──────────────────────────────────────────

    /**
     * Reviews of orders a designer took in their own name. Reviews of
     * atelier orders count for the atelier, not the designer's profile.
     */
    public function scopePersonal(\Illuminate\Database\Eloquent\Builder $query): \Illuminate\Database\Eloquent\Builder
    {
        return $query->whereDoesntHave('order', fn (\Illuminate\Database\Eloquent\Builder $order) => $order->whereNotNull('organization_id'));
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewer_id');
    }

    public function designer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'designer_id');
    }

    // ── Helpers ────────────────────────────────────────────────

    public function hasDesignerResponse(): bool
    {
        return $this->designer_response !== null;
    }

    public function ratingLabel(): string
    {
        return match ($this->rating) {
            1 => 'Poor',
            2 => 'Below Average',
            3 => 'Average',
            4 => 'Good',
            5 => 'Excellent',
            default => 'Unknown',
        };
    }
}
