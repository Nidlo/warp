<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Specialization extends Model
{
    use HasFactory, HasUuids;

    protected $fillable = [
        'name',
        'slug',
        'is_default',
        'is_quick_filter',
    ];

    protected function casts(): array
    {
        return [
            'is_default' => 'boolean',
            'is_quick_filter' => 'boolean',
        ];
    }
}
