<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Cost-book entry on an order. Generalised from the old `OrderMaterial`
 * shape (rename via the 2026_05_12 migration): same `name + unit_cost +
 * quantity + is_purchased` mechanics, plus `item_type` (DB-driven via
 * blueprint_options.item_type), an optional `description`, and a free-form
 * `metadata` JSONB array of `{label, value}` pairs for ad-hoc details
 * (supplier, colour, fabric weight, etc.).
 *
 * @property string $name
 * @property-read int $total_cost
 */
class OrderItem extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'order_items';

    protected $attributes = [
        'is_purchased' => false,
        'quantity' => 1,
    ];

    protected $fillable = [
        'order_id',
        'item_type',
        'name',
        'description',
        'metadata',
        'unit_cost',
        'quantity',
        'is_purchased',
    ];

    protected function casts(): array
    {
        return [
            'unit_cost' => 'integer',
            'quantity' => 'integer',
            'is_purchased' => 'boolean',
            'metadata' => 'array',
        ];
    }

    protected function totalCost(): Attribute
    {
        return Attribute::get(fn (): int => $this->unit_cost * $this->quantity);
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }
}
