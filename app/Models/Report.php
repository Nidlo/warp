<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\ReportCategory;
use App\Enums\ReportStatus;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

class Report extends Model
{
    use HasFactory, HasUuids;

    protected $fillable = [
        'reporter_id',
        'target_type',
        'target_id',
        'reason',
        'category',
        'status',
        'resolution_notes',
        'resolved_at',
        'resolved_by',
        'metadata',
    ];

    protected function casts(): array
    {
        return [
            'category' => ReportCategory::class,
            'status' => ReportStatus::class,
            'resolved_at' => 'datetime',
            'metadata' => 'array',
        ];
    }

    public function target(): MorphTo
    {
        return $this->morphTo();
    }

    public function reporter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reporter_id');
    }

    public function resolvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'resolved_by');
    }

    public function isOpen(): bool
    {
        return $this->status === ReportStatus::Open;
    }

    public function isResolved(): bool
    {
        return $this->status === ReportStatus::Resolved;
    }

    public function isDismissed(): bool
    {
        return $this->status === ReportStatus::Dismissed;
    }
}
