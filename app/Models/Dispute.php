<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\DisputeResolution;
use App\Enums\DisputeStatus;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Dispute extends Model
{
    use HasFactory, HasUuids;

    protected $fillable = [
        'order_id',
        'opened_by',
        'assigned_to',
        'status',
        'resolution',
        'amount',
        'reason',
        'resolution_notes',
        'opened_at',
        'resolved_at',
        'closed_at',
        'metadata',
    ];

    protected function casts(): array
    {
        return [
            'status' => DisputeStatus::class,
            'resolution' => DisputeResolution::class,
            'amount' => 'integer',
            'opened_at' => 'datetime',
            'resolved_at' => 'datetime',
            'closed_at' => 'datetime',
            'metadata' => 'array',
        ];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function openedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'opened_by');
    }

    public function assignedTo(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_to');
    }

    public function evidence(): HasMany
    {
        return $this->hasMany(DisputeEvidence::class)->orderBy('created_at');
    }

    public function isOpen(): bool
    {
        return $this->status === DisputeStatus::Open;
    }

    public function isInvestigating(): bool
    {
        return $this->status === DisputeStatus::Investigating;
    }

    public function isResolved(): bool
    {
        return $this->status === DisputeStatus::Resolved;
    }

    public function isClosed(): bool
    {
        return $this->status === DisputeStatus::Closed;
    }
}
