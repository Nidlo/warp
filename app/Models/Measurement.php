<?php

declare(strict_types=1);

namespace App\Models;

use App\Casts\EnvelopeEncrypted;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Measurement extends Model
{
    use HasFactory, HasUuids, SoftDeletes;

    protected $fillable = [
        'user_id',
        'pending_client_phone',
        'label',
        'data_mm',
        'manual_overrides_mm',
        'landmarks_normalized',
        'photo_url',
        'photo_public_id',
        'photo_disk',
        'confirmed_at',
        'pending_invite_sent_at',
        'pending_reminder_sent_at',
        'source',
        'is_default',
    ];

    /**
     * `ai_baseline_mm` is intentionally excluded from `$fillable` , it is the
     * frozen AI snapshot at extraction time and must be set server-side via
     * `MeasurementService`, never via mass-assignment from a mutation input.
     * (B-LV-05)
     *
     * The legacy `data` (cm/inches per profile) and `unit` columns were
     * dropped in S1c , the canonical store is now `data_mm` (integer mm).
     * Mutation inputs still carry `unit` to signal the user's input unit;
     * the service converts to mm at the boundary.
     */
    protected function casts(): array
    {
        return [
            // Body measurements are the single most sensitive D-01 PII
            // in the system. Envelope-encrypted under the 'measurements'
            // DEK by Inc 1C-a. The correction_examples SQL view was
            // dropped in the same migration; CorrectionExportService
            // now explodes per-field training rows in PHP after the
            // cast decrypts each measurement.
            'data_mm' => EnvelopeEncrypted::class.':measurements,array',
            'ai_baseline_mm' => EnvelopeEncrypted::class.':measurements,array',
            'manual_overrides_mm' => EnvelopeEncrypted::class.':measurements,array',
            'landmarks_normalized' => 'array',
            'confirmed_at' => 'datetime',
            'pending_invite_sent_at' => 'datetime',
            'pending_reminder_sent_at' => 'datetime',
            'is_default' => 'boolean',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function snapshots(): HasMany
    {
        // `seq DESC` is strictly monotonic per table; `recorded_at`
        // collisions on fast back-to-back saves can't reorder snapshots.
        return $this->hasMany(MeasurementSnapshot::class)
            ->orderByDesc('seq');
    }

    /**
     * Walk-in measurements awaiting account creation , `user_id` is null and
     * the row is keyed by `pending_client_phone`. Claimed at signup via
     * AuthService::claimMeasurementsByPhone().
     */
    public function scopePending(Builder $query): Builder
    {
        return $query->whereNull('user_id')->whereNotNull('pending_client_phone');
    }

    /**
     * Rows that belong to a real user. The default state for self-service
     * measurements + post-claim walk-in measurements.
     */
    public function scopeOwned(Builder $query): Builder
    {
        return $query->whereNotNull('user_id');
    }
}
