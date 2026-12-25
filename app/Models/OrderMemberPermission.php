<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One atelier member's access to one part of one order, set by the owner
 * over what their role gives.
 *
 * @property string $id
 * @property string $order_id
 * @property string $user_id
 * @property string $permission
 * @property bool $allowed
 */
class OrderMemberPermission extends Model
{
    use HasUuids;

    protected $fillable = [
        'order_id',
        'user_id',
        'permission',
        'allowed',
    ];

    protected function casts(): array
    {
        return [
            'allowed' => 'boolean',
        ];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
