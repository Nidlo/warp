<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * An invitation to join an atelier with a role. The plain token is shown
 * to the inviter once, in the link, and never stored.
 *
 * @property string $id
 * @property string $organization_id
 * @property string $atelier_role_id
 * @property string|null $invited_by
 * @property string|null $contact
 * @property string|null $invitee_id
 * @property string $token_hash
 * @property Carbon $expires_at
 * @property Carbon|null $used_at
 * @property string|null $used_by
 * @property Carbon|null $revoked_at
 * @property Carbon $created_at
 */
class OrganizationInvitation extends Model
{
    use HasUuids;

    protected $fillable = [
        'organization_id',
        'atelier_role_id',
        'invited_by',
        'contact',
        'invitee_id',
        'token_hash',
        'expires_at',
        'used_at',
        'used_by',
        'revoked_at',
    ];

    protected function casts(): array
    {
        return [
            'expires_at' => 'datetime',
            'used_at' => 'datetime',
            'revoked_at' => 'datetime',
        ];
    }

    public static function hashToken(string $token): string
    {
        return hash('sha256', $token);
    }

    /** pending, used, revoked or expired. */
    public function status(): string
    {
        return match (true) {
            $this->used_at !== null => 'used',
            $this->revoked_at !== null => 'revoked',
            $this->expires_at->isPast() => 'expired',
            default => 'pending',
        };
    }

    /** @return BelongsTo<Organization, $this> */
    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    /** @return BelongsTo<AtelierRole, $this> */
    public function role(): BelongsTo
    {
        return $this->belongsTo(AtelierRole::class, 'atelier_role_id');
    }
}
