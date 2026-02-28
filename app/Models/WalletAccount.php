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

class WalletAccount extends Model
{
    use HasFactory, HasUuids;

    protected $fillable = [
        'user_id',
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
