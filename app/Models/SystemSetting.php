<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Key/value store for admin-mutable runtime config. The primary key is
 * the string `key` (no surrogate id) - there's only ever one row per
 * setting. Reads are cached for an hour because settings change rarely
 * but are read on every request that touches the integration they
 * back. `put()` writes the row + busts the cache atomically.
 */
class SystemSetting extends Model
{
    public $incrementing = false;

    protected $primaryKey = 'key';

    protected $keyType = 'string';

    protected $fillable = [
        'key',
        'value',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'value' => 'array',
        ];
    }

    public function updatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    /**
     * Read a setting with a default. Caches the resolved value for an
     * hour so a hot path doesn't hit the DB on every request.
     */
    public static function get(string $key, mixed $default = null): mixed
    {
        $cached = Cache::remember(
            self::cacheKey($key),
            now()->addHour(),
            fn (): mixed => self::query()->find($key)?->value ?? null,
        );

        return $cached ?? $default;
    }

    /**
     * Upsert + bust cache, again on rollback so a read inside the
     * transaction cannot leave the uncommitted value cached. Auto-attributes `updated_by` to the current
     * authenticated user when one is present (audit_logs has the full
     * timeline; this is just the most-recent-toucher pointer).
     */
    public static function put(string $key, mixed $value): self
    {
        $row = self::query()->updateOrCreate(
            ['key' => $key],
            [
                'value' => $value,
                'updated_by' => Auth::id(),
            ],
        );

        Cache::forget(self::cacheKey($key));
        DB::afterRollBack(fn () => Cache::forget(self::cacheKey($key)));

        return $row;
    }

    private static function cacheKey(string $key): string
    {
        return "system_setting:{$key}";
    }
}
