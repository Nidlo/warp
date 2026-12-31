<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\OrderStatus;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One production stage of an order, copied from a template when the order was confirmed, so later template edits leave the order alone.
 *
 * @property string $id
 * @property string $order_id
 * @property string $name
 * @property int $position
 * @property OrderStatus $maps_to
 */
class OrderStep extends Model
{
    use HasUuids;

    protected $fillable = [
        'order_id',
        'name',
        'position',
        'maps_to',
    ];

    protected function casts(): array
    {
        return [
            'position' => 'integer',
            'maps_to' => OrderStatus::class,
        ];
    }

    protected function mapsToValue(): Attribute
    {
        return Attribute::get(fn (): string => $this->maps_to->value);
    }

    /** @return BelongsTo<Order, $this> */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }
}
