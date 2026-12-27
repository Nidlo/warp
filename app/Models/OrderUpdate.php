<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\OrderStatus;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OrderUpdate extends Model
{
    use HasFactory, HasUuids;

    protected $fillable = [
        'order_id',
        'from_status',
        'to_status',
        'notes',
        'photos',
        'updated_by',
        'proceeded_without_deposit',
        'step_id',
    ];

    protected function casts(): array
    {
        return [
            'from_status' => OrderStatus::class,
            'to_status' => OrderStatus::class,
            'photos' => 'array',
            'proceeded_without_deposit' => 'boolean',
        ];
    }

    protected function fromStatusValue(): Attribute
    {
        return Attribute::get(fn (): string => $this->from_status->value);
    }

    protected function toStatusValue(): Attribute
    {
        return Attribute::get(fn (): string => $this->to_status->value);
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    /** @return BelongsTo<OrderStep, $this> */
    public function step(): BelongsTo
    {
        return $this->belongsTo(OrderStep::class, 'step_id');
    }

    public function updatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
}
