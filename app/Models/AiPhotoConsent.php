<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;

/**
 * The user's consent to send one scan's photo to the AI measurer.
 *
 * @property string $id
 * @property string $user_id
 * @property string $consent_version
 * @property string|null $ip
 * @property Carbon|null $revoked_at
 */
class AiPhotoConsent extends Model
{
    use HasUuids;

    protected $fillable = ['user_id', 'consent_version', 'ip', 'revoked_at'];

    protected function casts(): array
    {
        return ['revoked_at' => 'datetime'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function scanJob(): HasOne
    {
        return $this->hasOne(MeasurementScanJob::class, 'ai_photo_consent_id');
    }
}
