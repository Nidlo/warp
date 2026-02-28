<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\ExternalPaymentMethod;
use App\Enums\ExternalPaymentStatus;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ExternalPayment extends Model
{
    use HasFactory, HasUuids;

    protected $fillable = [
        'order_id',
        'recorded_by',
        'confirmed_by',
        'amount',
        'method',
        'status',
        'paid_at',
        'notes',
        'rejection_reason',
        'proof_images',
        'metadata',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'integer',
            'method' => ExternalPaymentMethod::class,
            'status' => ExternalPaymentStatus::class,
            'paid_at' => 'date',
            'proof_images' => 'array',
            'metadata' => 'array',
        ];
    }

    // ── Relationships ────────────────────────────────────────────

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function recorder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }

    public function confirmer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'confirmed_by');
    }

    // ── Helpers ──────────────────────────────────────────────────

    public function isPending(): bool
    {
        return $this->status === ExternalPaymentStatus::Pending;
    }

    public function isConfirmed(): bool
    {
        return $this->status === ExternalPaymentStatus::Confirmed;
    }

    public function isRejected(): bool
    {
        return $this->status === ExternalPaymentStatus::Rejected;
    }

    // ── Computed Attributes ──────────────────────────────────────

    protected function statusValue(): Attribute
    {
        return Attribute::get(fn (): string => $this->status->value);
    }

    protected function methodValue(): Attribute
    {
        return Attribute::get(fn (): string => $this->method->value);
    }

    protected function methodLabel(): Attribute
    {
        return Attribute::get(fn (): string => $this->method->label());
    }

    protected function statusLabel(): Attribute
    {
        return Attribute::get(fn (): string => $this->status->label());
    }
}
