<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Spatie\Sluggable\HasSlug;
use Spatie\Sluggable\SlugOptions;

class DesignerProfile extends Model
{
    use HasFactory, HasSlug, HasUuids, SoftDeletes;

    protected $table = 'designer_profiles';

    protected $fillable = [
        'user_id',
        'display_name',
        'bio',
        'specializations',
        'pricing_min',
        'pricing_max',
        'portfolio_images',
        'equipment',
        'years_of_experience',
        'experience_level',
        'certifications',
        'training',
        'education',
        'workshop_name',
        'workshop_address',
        'workshop_lat',
        'workshop_lng',
        'languages',
        'social_links',
        'terms_accepted_at',
        'is_accepting_orders',
        'profile_completeness',
        'profile_views_count',
        'profile_views_this_week',
    ];

    protected function casts(): array
    {
        return [
            'specializations' => 'array',
            'portfolio_images' => 'array',
            'equipment' => 'array',
            'certifications' => 'array',
            'training' => 'array',
            'education' => 'array',
            'languages' => 'array',
            'social_links' => 'array',
            'is_accepting_orders' => 'boolean',
            'pricing_min' => 'integer',
            'pricing_max' => 'integer',
            'years_of_experience' => 'integer',
            'workshop_lat' => 'decimal:8',
            'workshop_lng' => 'decimal:8',
            'rating_avg' => 'decimal:2',
            'on_time_rate' => 'decimal:2',
            'total_reviews' => 'integer',
            'orders_completed' => 'integer',
            'response_time_avg' => 'integer',
            'profile_completeness' => 'integer',
            'profile_views_count' => 'integer',
            'profile_views_this_week' => 'integer',
            'terms_accepted_at' => 'datetime',
        ];
    }

    public function getSlugOptions(): SlugOptions
    {
        return SlugOptions::create()
            ->generateSlugsFrom(function (DesignerProfile $model): string {
                return $model->display_name ?? $model->user?->full_name ?? 'designer';
            })
            ->saveSlugsTo('slug')
            ->slugsShouldBeNoLongerThan(120);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function reviews(): HasMany
    {
        return $this->hasMany(Review::class, 'designer_id', 'user_id');
    }

    /**
     * Scope: only profiles visible in search (>= 70% complete).
     */
    public function scopeSearchable(Builder $query): Builder
    {
        return $query->where('profile_completeness', '>=', 70);
    }

    /**
     * Scope: only profiles currently accepting orders.
     */
    public function scopeAcceptingOrders(Builder $query): Builder
    {
        return $query->where('is_accepting_orders', true);
    }

    /**
     * Calculate and persist profile completeness score.
     */
    public function recalculateCompleteness(): int
    {
        $score = $this->calculateCompleteness();
        $this->update(['profile_completeness' => $score]);

        return $score;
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
