<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\MomoNetwork;
use App\Enums\WalletType;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property string $id
 * @property string|null $user_id
 * @property string|null $organization_id
 * @property string $account_number
 * @property string $account_name
 * @property MomoNetwork|null $network
 */
class WalletAccount extends Model
{
    use HasFactory, HasUuids;

    protected $fillable = [
        'user_id',
        'organization_id',
        'type',
        'account_number',
        'account_name',
        'bank_code',
        'network',
        'is_primary',
        'is_verified',
        'verified_at',
        'metadata',
    ];

    protected function casts(): array
    {
        return [
            'type' => WalletType::class,
            'network' => MomoNetwork::class,
            'is_primary' => 'boolean',
            'is_verified' => 'boolean',
            'verified_at' => 'datetime',
            'metadata' => 'array',
        ];
    }

    // ── Relationships ────────────────────────────────────────────

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<Organization, $this> */
    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class)->withTrashed();
    }

    /** The user or the atelier this account pays out to. */
    public function holder(): User|Organization
    {
        return $this->organization_id !== null ? $this->organization : $this->user;
    }

    // ── Scopes ───────────────────────────────────────────────────

    public function scopePrimary($query)
    {
        return $query->where('is_primary', true);
    }

    public function scopeVerified($query)
    {
        return $query->where('is_verified', true);
    }

    // ── Computed Attributes ──────────────────────────────────────

    protected function networkLabel(): Attribute
    {
        return Attribute::get(fn (): ?string => $this->network?->label());
    }

    protected function typeValue(): Attribute
    {
        return Attribute::get(fn (): string => $this->type->value);
    }

    protected function networkValue(): Attribute
    {
        return Attribute::get(fn (): ?string => $this->network?->value);
    }
}
