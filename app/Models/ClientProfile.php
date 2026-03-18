<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ClientProfile extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'client_profiles';

    protected $fillable = [
        'user_id',
        'fashion_interests',
        'body_type',
        'budget_min',
        'budget_max',
        'gender_preference',
        'style_notes',
    ];

    protected function casts(): array
    {
        return [
            'fashion_interests' => 'array',
            'budget_min' => 'integer',
            'budget_max' => 'integer',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
