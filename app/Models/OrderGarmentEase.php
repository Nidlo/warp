<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OrderGarmentEase extends Model
{
    use HasUuids;

    protected $fillable = [
        'order_id',
        'section',
        'field',
        'delta_mm',
        'note',
        'created_by_user_id',
    ];

    protected function casts(): array
    {
        return [
            'delta_mm' => 'integer',
        ];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }
}
