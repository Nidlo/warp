<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OrderMaterial extends Model
{
    use HasFactory, HasUuids;

    protected $attributes = [
        'is_purchased' => false,
        'quantity' => 1,
    ];

    protected $fillable = [
        'order_id',
        'name',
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
