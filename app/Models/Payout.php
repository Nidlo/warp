<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\PaymentProvider;
use App\Enums\PayoutStatus;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Payout extends Model
{
    use HasFactory, HasUuids;

    protected $fillable = [
        'payment_id',
        'designer_id',
        'order_id',
        'gross_amount',
        'platform_fee',
        'fee_rate',
        'net_amount',
        'provider',
        'status',
        'attempt_count',
        'last_attempt_at',
        'last_error',
        'reference',
        'provider_reference',
        'recipient_phone',
        'recipient_network',
        'recipient_name',
        'transferred_at',
        'metadata',
    ];

    protected function casts(): array
    {
        return [
            'gross_amount' => 'integer',
            'platform_fee' => 'integer',
            'fee_rate' => 'integer',
            'net_amount' => 'integer',
            'attempt_count' => 'integer',
            'last_attempt_at' => 'datetime',
            'provider' => PaymentProvider::class,
            'status' => PayoutStatus::class,
            'transferred_at' => 'datetime',
            'metadata' => 'array',
        ];
    }

    // ── Computed Attributes ──────────────────────────────────────

    protected function statusValue(): Attribute
    {
        return Attribute::get(fn (): string => $this->status->value);
    }

    protected function providerValue(): Attribute
    {
        return Attribute::get(fn (): string => $this->provider->value);
    }

    // ── Relationships ────────────────────────────────────────────

    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class);
    }

    public function designer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'designer_id');
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    // ── Helpers ──────────────────────────────────────────────────

    public function isPending(): bool
    {
        return $this->status === PayoutStatus::Pending;
    }

    public function isSuccess(): bool
    {
        return $this->status === PayoutStatus::Success;
    }

    public function isFailed(): bool
    {
        return $this->status === PayoutStatus::Failed;
    }

    public function isWalletPending(): bool
    {
        return $this->status === PayoutStatus::WalletPending;
    }
}
