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
    ];

    protected function casts(): array
    {
        return [
            'rating' => 'integer',
            'photos' => 'array',
            'designer_responded_at' => 'datetime',
        ];
    }

    // ── Relationships ──────────────────────────────────────────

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
