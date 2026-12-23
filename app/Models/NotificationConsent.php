<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\ConsentSource;
use App\Enums\NotificationCategory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * One consent given or withdrawn. Rows are never changed or deleted by the
 * app: the history is the record.
 *
 * @property string $id
 * @property string $user_id
 * @property NotificationCategory|null $category
 * @property string $channel
 * @property bool $granted
 * @property ConsentSource $source
 * @property Carbon $created_at
 */
class NotificationConsent extends Model
{
    use HasUuids;

    public const UPDATED_AT = null;

    protected $fillable = ['user_id', 'category', 'channel', 'granted', 'source'];

    protected function casts(): array
    {
        return [
            'category' => NotificationCategory::class,
            'granted' => 'boolean',
            'source' => ConsentSource::class,
            'created_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(fn (): never => throw new LogicException('Consent records are append-only.'));
        static::deleting(fn (): never => throw new LogicException('Consent records are append-only.'));
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
