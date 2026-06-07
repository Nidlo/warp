<?php

declare(strict_types=1);

namespace App\Models;

use App\Services\Profile\DesignerStats;
use App\Services\Profile\DesignerStatsService;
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

    /**
     * Memoized live stats for the lifetime of this model instance. One
     * service call regardless of how many of the @method stat fields the
     * GraphQL query selected. Set to `DesignerStats::zeros()` when the
     * owner has hidden the stats section.
     */
    private ?DesignerStats $cachedStats = null;

    private bool $statsHidden = false;

    /**
     * Privacy-first default visibility for the public profile. Sensitive
     * sections (the studio's exact name + street address + map pin) are
     * OFF until the designer explicitly opts in; everything that helps a
     * prospective client trust them is ON. The owner viewing their own
     * profile ignores this map entirely.
     *
     * `displayName`, `avatar`, `specializations`, `slug` and
     * `isAcceptingOrders` are intentionally NOT here: they're the minimum
     * a marketplace listing must show to function, so they're always
     * public and not user-toggleable. `phone` / `email` are never public
     * regardless and aren't part of this map.
     *
     * @var array<string, bool>
     */
    public const DEFAULT_PUBLIC_VISIBILITY = [
        'bio' => true,
        'pricing' => true,
        'portfolio' => true,
        'experience' => true,
        'stats' => true,
        'city' => true,
        'workshop' => false,
    ];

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
        'public_visibility',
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
            'public_visibility' => 'array',
            'is_accepting_orders' => 'boolean',
            'pricing_min' => 'integer',
            'pricing_max' => 'integer',
            'years_of_experience' => 'integer',
            'workshop_lat' => 'decimal:8',
            'workshop_lng' => 'decimal:8',
            'rating_avg' => 'decimal:2',
            'on_time_rate' => 'decimal:2',
            'performance_flagged_at' => 'datetime',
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
                // A designer who became a designer but hasn't set a display
                // name (or even a personal name yet) must STILL get a unique,
                // shareable slug. The old 'designer' fallback collided for
                // everyone in that state and Spatie's -1/-2 disambiguation
                // produced opaque URLs. A short token off the row's own UUID
                // is stable, unique, and resolvable from day one; the slug
                // upgrades to a pretty one the moment they set a name.
                $name = $model->display_name ?: $model->user?->full_name;

                if (filled($name)) {
                    return $name;
                }

                // `user_id` is assigned by the relation before any model
                // event fires, so it's reliably present here even though
                // the row's own UUID may not be (trait boot order).
                return 'designer-'.substr((string) $model->user_id, 0, 8);
            })
            ->saveSlugsTo('slug')
            ->slugsShouldBeNoLongerThan(120)
            // Collision handling. The FIRST/only designer with a given
            // name keeps the clean slug (e.g. `fd`). Same-name collisions
            // do NOT get sequential `-1/-2` - those are ugly AND let
            // anyone enumerate (`fd-1`, `fd-2`, ...) and count how many
            // same-named designers exist. Instead append a short random
            // token (`fd-k7x2`): unpredictable, unguessable, still short.
            // Spatie's makeSlugUnique loop re-rolls until the DB unique
            // constraint is satisfied, so a rare token clash self-heals.
            ->usingSuffixGenerator(
                fn (string $slug, int $iteration): string => bin2hex(random_bytes(2))
            );
    }

    /**
     * Fill `slug` for a row that somehow has none (factory / seeder / raw
     * insert that bypassed Spatie's model events). Spatie regenerates from
     * the source whenever it saves a model with an empty slug, so a plain
     * save() is enough. No-op when the slug is already set.
     */
    public function ensureSlug(): void
    {
        if (filled($this->slug)) {
            return;
        }

        // Spatie regenerates the slug on Eloquent's `updating` event, but
        // that event only fires when the row is dirty. A NULL slug on its
        // own isn't a dirty attribute, so a bare save() would no-op and
        // leave the slug NULL. Nudging the attribute makes the save go
        // through; Spatie's saving hook then overwrites this placeholder
        // with the real slug derived from the name (or the fallback).
        $this->slug = '';
        $this->save();
    }

    /**
     * The effective visibility map: the designer's stored choices layered
     * over the privacy-first defaults. Unknown / stale keys in the stored
     * map are ignored so a future default addition is private-by-default
     * for everyone until they opt in.
     *
     * @return array<string, bool>
     */
    public function effectiveVisibility(): array
    {
        $stored = is_array($this->public_visibility) ? $this->public_visibility : [];
        $map = self::DEFAULT_PUBLIC_VISIBILITY;

        foreach (array_keys($map) as $section) {
            if (array_key_exists($section, $stored)) {
                $map[$section] = (bool) $stored[$section];
            }
        }

        return $map;
    }

    /**
     * Whether a toggleable section is visible to the public. Sections that
     * aren't in the map (always-public identity fields) return true.
     */
    public function isSectionPublic(string $section): bool
    {
        return $this->effectiveVisibility()[$section] ?? true;
    }

    /**
     * Scrub sections the designer has marked private from THIS in-memory
     * model so a non-owner GraphQL request can't read them. This is the
     * server-side enforcement - the FE also hides them, but never trust
     * the client. Numeric stat columns are NON-NULL in the schema, so
     * hiding `stats` zeroes them rather than nulling (a hidden stat reads
     * as "not disclosed", and the contract stays intact).
     *
     * `city` lives on the related User, so the caller scrubs that.
     */
    public function applyPublicVisibility(): void
    {
        $vis = $this->effectiveVisibility();

        if (! $vis['bio']) {
            $this->bio = null;
        }
        if (! $vis['pricing']) {
            $this->pricing_min = null;
            $this->pricing_max = null;
        }
        if (! $vis['portfolio']) {
            $this->portfolio_images = [];
        }
        if (! $vis['experience']) {
            $this->years_of_experience = null;
        }
        if (! $vis['stats']) {
            // The legacy column writes are kept so any code path that
            // reads the columns directly still sees zeros; the GraphQL
            // fields now route through compute* methods that honor this
            // flag.
            $this->statsHidden = true;
            $this->rating_avg = 0;
            $this->total_reviews = 0;
            $this->orders_completed = 0;
            $this->on_time_rate = 0;
            $this->response_time_avg = null;
        }
        if (! $vis['workshop']) {
            $this->workshop_name = null;
            $this->workshop_address = null;
            $this->workshop_lat = null;
            $this->workshop_lng = null;
        }

        // Social links carry their own per-entry public flag (set by the
        // designer in the editor). For a non-owner request we hard-strip
        // every entry where public is not true so a private handle never
        // leaves the server, even if the FE forgot to filter.
        $links = is_array($this->social_links) ? $this->social_links : [];
        $publicLinks = [];
        foreach ($links as $platform => $entry) {
            if (is_array($entry) && ! empty($entry['public']) && isset($entry['value']) && $entry['value'] !== '') {
                $publicLinks[$platform] = $entry;
            }
        }
        $this->social_links = $publicLinks === [] ? null : $publicLinks;
    }

    /**
     * Live track-record metrics for this designer (Lighthouse `@method`
     * resolvers below all delegate here). Memoized so a query that selects
     * five stat fields still hits the database once. Returns zeroed stats
     * when the owner has marked the stats section private.
     */
    public function stats(): DesignerStats
    {
        if ($this->statsHidden) {
            return DesignerStats::zeros();
        }

        return $this->cachedStats ??= app(DesignerStatsService::class)
            ->forUser($this->user_id);
    }

    public function computeRatingAvg(): float
    {
        return $this->stats()->ratingAvg;
    }

    public function computeTotalReviews(): int
    {
        return $this->stats()->totalReviews;
    }

    public function computeOrdersCompleted(): int
    {
        return $this->stats()->ordersCompleted;
    }

    public function computeActiveOrders(): int
    {
        return $this->stats()->activeOrders;
    }

    public function computeOnTimeRate(): float
    {
        return $this->stats()->onTimeRate;
    }

    public function computeResponseTimeAvg(): ?int
    {
        return $this->stats()->responseTimeAvg;
    }

    /**
     * Average creation-to-Ready lifecycle length in days across this
     * designer's finished orders. Admin-facing turnaround metric; null when
     * there are no finished orders yet.
     */
    public function computeAvgTurnaroundDays(): ?float
    {
        return $this->stats()->avgTurnaroundDays;
    }

    public function isPerformanceFlagged(): bool
    {
        return $this->performance_flagged_at !== null;
    }

    /**
     * Recompute and persist the internal performance-review flag from live
     * order data. Sets `performance_flagged_at` + reason when the designer is
     * underperforming, clears them when they recover. Returns true when the
     * flag state changed (so the caller can count + audit-log transitions).
     * The flag is internal only and never enters the public GraphQL schema.
     */
    public function syncPerformanceFlag(): bool
    {
        $reason = app(DesignerStatsService::class)->performanceFlagReason($this->user_id);

        $wasFlagged = $this->performance_flagged_at !== null;
        $shouldFlag = $reason !== null;

        if (! $wasFlagged && ! $shouldFlag) {
            return false;
        }

        if ($shouldFlag) {
            $changed = ! $wasFlagged || $this->performance_flag_reason !== $reason;
            if ($changed) {
                $this->performance_flagged_at ??= now();
                $this->performance_flag_reason = $reason;
                $this->save();
            }

            return $changed;
        }

        $this->performance_flagged_at = null;
        $this->performance_flag_reason = null;
        $this->save();

        return true;
    }

    /**
     * Scope: only designers currently flagged for a performance review.
     */
    public function scopeFlaggedForReview(Builder $query): Builder
    {
        return $query->whereNotNull('performance_flagged_at');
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
        foreach (self::COMPLETENESS_WEIGHTS as $key => $weight) {
            if ($this->completenessItem($key)) {
                $score += $weight;
            }
        }

        return $score;
    }

    /**
     * Per-item completeness map, keyed for the dashboard checklist UI.
     * True means the designer has done it; false is still on their
     * todo list. Lets the FE show specific missing items instead of a
     * generic "complete your profile" banner.
     *
     * @return array<string, bool>
     */
    public function computeCompletenessChecklist(): array
    {
        $checklist = [];
        foreach (array_keys(self::COMPLETENESS_WEIGHTS) as $key) {
            $checklist[$key] = $this->completenessItem($key);
        }

        return $checklist;
    }

    /**
     * Weights for each completeness item. Sums to 100. Sourcing both
     * calculateCompleteness() and computeCompletenessChecklist() from
     * one map keeps score + checklist in lockstep so they can't drift.
     */
    private const COMPLETENESS_WEIGHTS = [
        'avatar' => 10,
        'bio' => 15,
        'portfolio' => 25,
        'specializations' => 15,
        'pricing' => 15,
        'city' => 10,
        'ordersCompleted' => 10,
    ];

    private function completenessItem(string $key): bool
    {
        return match ($key) {
            'avatar' => (bool) $this->user?->avatar_url,
            'bio' => (bool) $this->bio,
            'portfolio' => is_array($this->portfolio_images)
                && count($this->portfolio_images) >= 3,
            'specializations' => is_array($this->specializations)
                && count($this->specializations) > 0,
            'pricing' => (bool) $this->pricing_min && (bool) $this->pricing_max,
            'city' => (bool) $this->user?->city,
            'ordersCompleted' => $this->computeOrdersCompleted() > 0,
            default => false,
        };
    }
}
