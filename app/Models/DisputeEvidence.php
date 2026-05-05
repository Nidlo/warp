<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DisputeEvidence extends Model
{
    use HasFactory, HasUuids;

    public $timestamps = false;

    protected $table = 'dispute_evidence';

    protected $fillable = [
        'dispute_id',
        'uploaded_by',
        'kind',
        'imagekit_url',
        'imagekit_file_id',
        'message_snapshot',
        'caption',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'message_snapshot' => 'array',
            'created_at' => 'datetime',
        ];
    }

    public function dispute(): BelongsTo
    {
        return $this->belongsTo(Dispute::class);
    }

    public function uploadedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }
}
