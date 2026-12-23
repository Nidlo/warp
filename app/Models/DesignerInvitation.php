<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * A one-time code that lets one user become a designer. The plain code is
 * shown to the issuing admin once and never stored.
 *
 * @property string $id
 * @property string $code_hash
 * @property string|null $note
 * @property string|null $created_by
 * @property string|null $used_by
 * @property Carbon|null $used_at
 * @property Carbon|null $expires_at
 */
class DesignerInvitation extends Model
{
    use HasUuids;

    protected $fillable = ['code_hash', 'note', 'created_by', 'used_by', 'used_at', 'expires_at'];

    protected function casts(): array
    {
        return [
            'used_at' => 'datetime',
            'expires_at' => 'datetime',
        ];
    }

    /**
     * Create an invitation and return it with its plain code. Codes are
     * 12 characters from an alphabet without look-alikes (0/O, 1/I/L).
     *
     * @return array{invitation: self, code: string}
     */
    public static function issue(?User $admin, ?string $note = null, ?Carbon $expiresAt = null): array
    {
        $alphabet = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';
        $code = '';
        for ($i = 0; $i < 12; $i++) {
            $code .= $alphabet[random_int(0, strlen($alphabet) - 1)];
        }

        $invitation = self::query()->create([
            'code_hash' => self::hashCode($code),
            'note' => $note,
            'created_by' => $admin?->id,
            'expires_at' => $expiresAt,
        ]);

        return ['invitation' => $invitation, 'code' => $code];
    }

    /**
     * Codes are matched case- and space-insensitively, as people type them.
     */
    public static function hashCode(string $code): string
    {
        return hash('sha256', Str::upper(preg_replace('/[\s-]+/', '', $code) ?? ''));
    }

    public function isUsable(): bool
    {
        return $this->used_at === null
            && ($this->expires_at === null || $this->expires_at->isFuture());
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'used_by');
    }
}
