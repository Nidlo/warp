<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class Profile extends Model
{
    use HasFactory, HasUuids, SoftDeletes;

    protected $fillable = [
        'user_id',
        'bio',
        'specializations',
        'pricing_min',
        'pricing_max',
        'portfolio_images',
        'is_organization',
        'org_name',
        'team_size',
        'equipment',
        'is_accepting_orders',
        'profile_completeness',
    ];

    protected function casts(): array
    {
        return [
            'specializations' => 'array',
            'portfolio_images' => 'array',
            'equipment' => 'array',
            'is_organization' => 'boolean',
            'is_accepting_orders' => 'boolean',
            'pricing_min' => 'integer',
            'pricing_max' => 'integer',
            'rating_avg' => 'decimal:2',
            'on_time_rate' => 'decimal:2',
            'total_reviews' => 'integer',
            'orders_completed' => 'integer',
            'response_time_avg' => 'integer',
            'profile_completeness' => 'integer',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function calculateCompleteness(): int
    {
        $score = 0;

        if ($this->user?->avatar_url) {
            $score += 10;
        }
        if ($this->bio) {
            $score += 15;
        }
        if (is_array($this->portfolio_images) && count($this->portfolio_images) >= 3) {
            $score += 25;
        }
        if (is_array($this->specializations) && count($this->specializations) > 0) {
            $score += 15;
        }
        if ($this->pricing_min && $this->pricing_max) {
            $score += 15;
        }
        if ($this->user?->city) {
            $score += 10;
        }
        if ($this->orders_completed > 0) {
            $score += 10;
        }

        return $score;
    }
}
