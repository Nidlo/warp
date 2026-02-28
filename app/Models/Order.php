<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Enums\PaymentType;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;

class Order extends Model
{
    use HasFactory, HasUuids, SoftDeletes;

    protected $fillable = [
        'client_id',
        'designer_id',
        'measurement_id',
        'blueprint',
        'status',
        'budget_min',
        'budget_max',
        'counter_price',
        'counter_message',
        'decline_reason',
        'confirmed_price',
        'deadline',
        'is_rush',
        'notes',
        'delivered_at',
        'cancelled_at',
        'cancelled_by',
        'cancel_reason',
        'client_phone',
        'client_name',
        'is_internal',
        'deadline_start',
    ];

    protected function casts(): array
    {
        return [
            'blueprint' => 'array',
            'status' => OrderStatus::class,
            'budget_min' => 'integer',
            'budget_max' => 'integer',
            'counter_price' => 'integer',
            'confirmed_price' => 'integer',
            'deadline' => 'datetime',
            'deadline_start' => 'datetime',
            'delivered_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'is_rush' => 'boolean',
            'is_internal' => 'boolean',
        ];
    }

    protected function statusValue(): Attribute
    {
        return Attribute::get(fn (): string => $this->status->value);
    }

    protected function clientDisplayName(): Attribute
    {
        return Attribute::get(function (): string {
            if ($this->client_id !== null && $this->relationLoaded('client') && $this->client !== null) {
                return $this->client->full_name ?? $this->client_name ?? 'Client';
            }

            return $this->client_name ?? 'Walk-in Client';
        });
    }

    protected function hasLinkedClient(): Attribute
    {
        return Attribute::get(fn (): bool => $this->client_id !== null);
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(User::class, 'client_id');
    }

    public function designer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'designer_id');
    }

    public function measurement(): BelongsTo
    {
        return $this->belongsTo(Measurement::class);
    }

    public function cancelledBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by');
    }

    public function updates(): HasMany
    {
        return $this->hasMany(OrderUpdate::class)->orderBy('created_at');
    }

    public function materials(): HasMany
    {
        return $this->hasMany(OrderMaterial::class);
    }

    public function conversation(): HasOne
    {
        return $this->hasOne(Conversation::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    public function payouts(): HasMany
    {
        return $this->hasMany(Payout::class);
    }

    // ── Payment Computed Attributes ─────────────────────────────

    protected function paymentSummary(): Attribute
    {
        return Attribute::get(function (): ?array {
            if ($this->confirmed_price === null) {
                return null;
            }

            $payments = $this->relationLoaded('payments')
                ? $this->payments
                : $this->payments()->get();

            $hasDeposit = $payments->contains(
                fn (Payment $p) => $p->type === PaymentType::Deposit && $p->status === PaymentStatus::Success
            );
            $hasBalance = $payments->contains(
                fn (Payment $p) => $p->type === PaymentType::Balance && $p->status === PaymentStatus::Success
            );

            $depositAmount = (int) ceil($this->confirmed_price / 2);
            $balanceAmount = $this->confirmed_price - $depositAmount;

            return [
                'deposit_status' => $hasDeposit ? 'paid' : 'pending',
                'balance_status' => $hasBalance ? 'paid' : ($hasDeposit ? 'pending' : null),
                'deposit_amount' => $depositAmount,
                'balance_amount' => $balanceAmount,
            ];
        });
    }
}
