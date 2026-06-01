<?php

declare(strict_types=1);

namespace App\Models;

use App\Casts\EnvelopeEncrypted;
use App\Enums\PaymentMethod;
use App\Enums\PaymentProvider;
use App\Enums\PaymentStatus;
use App\Enums\PaymentType;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Payment extends Model
{
    use HasFactory, HasUuids;

    protected $fillable = [
        'order_id',
        'payer_id',
        'payment_link_id',
        'schedule_item_id',
        'amount',
        'nidlo_margin_pesewas',
        'total_charged_pesewas',
        'currency',
        'type',
        'method',
        'status',
        'reference',
        'idempotency_key',
        'provider',
        'provider_reference',
        'provider_status',
        'session_id',
        'paid_at',
        'refunded_at',
        'refund_reason',
        'metadata',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'amount' => 'integer',
            'nidlo_margin_pesewas' => 'integer',
            'total_charged_pesewas' => 'integer',
            'type' => PaymentType::class,
            'method' => PaymentMethod::class,
            'status' => PaymentStatus::class,
            'provider' => PaymentProvider::class,
            'paid_at' => 'datetime',
            'refunded_at' => 'datetime',
            // Raw Paystack/Moolre response. Encrypted at rest under
            // the 'payments' DEK (D-01) - the array surfaces to PHP
            // transparently for FE/admin reads.
            'metadata' => EnvelopeEncrypted::class.':payments,array',
        ];
    }

    // ── Computed Attributes (for GraphQL string serialization) ──

    protected function typeValue(): Attribute
    {
        return Attribute::get(fn (): string => $this->type->value);
    }

    protected function methodValue(): Attribute
    {
        return Attribute::get(fn (): string => $this->method->value);
    }

    protected function statusValue(): Attribute
    {
        return Attribute::get(fn (): string => $this->status->value);
    }

    protected function providerValue(): Attribute
    {
        return Attribute::get(fn (): string => $this->provider->value);
    }

    // ── Relationships ───────────────────────────────────────────

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function payer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'payer_id');
    }

    public function paymentLink(): BelongsTo
    {
        return $this->belongsTo(PaymentLink::class, 'payment_link_id');
    }

    public function payout(): HasOne
    {
        return $this->hasOne(Payout::class);
    }

    // ── Helpers ─────────────────────────────────────────────────

    public function isPending(): bool
    {
        return $this->status === PaymentStatus::Pending;
    }

    public function isSuccess(): bool
    {
        return $this->status === PaymentStatus::Success;
    }

    public function isFailed(): bool
    {
        return $this->status === PaymentStatus::Failed;
    }

    public function isMomo(): bool
    {
        return $this->method->isMomo();
    }
}
