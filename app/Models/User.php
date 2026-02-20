<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\UserRole;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;
use Spatie\Sluggable\HasSlug;
use Spatie\Sluggable\SlugOptions;

class User extends Authenticatable
{
    use HasApiTokens, HasFactory, HasSlug, HasUuids, Notifiable, SoftDeletes;

    protected $fillable = [
        'phone',
        'email',
        'name',
        'password',
        'role',
        'avatar_url',
        'city',
        'location_lat',
        'location_lng',
        'google_id',
        'apple_id',
        'is_verified',
        'trust_level',
        'phone_verified_at',
        'email_verified_at',
        'last_active_at',
        'deactivated_at',
    ];

    protected $hidden = [
        'password',
        'remember_token',
        'google_id',
        'apple_id',
    ];

    protected function casts(): array
    {
        return [
            'role' => UserRole::class,
            'is_verified' => 'boolean',
            'location_lat' => 'decimal:8',
            'location_lng' => 'decimal:8',
            'email_verified_at' => 'datetime',
            'phone_verified_at' => 'datetime',
            'last_active_at' => 'datetime',
            'deactivated_at' => 'datetime',
            'password' => 'hashed',
        ];
    }

    public function getSlugOptions(): SlugOptions
    {
        return SlugOptions::create()
            ->generateSlugsFrom('name')
            ->saveSlugsTo('slug')
            ->slugsShouldBeNoLongerThan(60);
    }

    public function profile(): HasOne
    {
        return $this->hasOne(Profile::class);
    }

    public function measurements(): HasMany
    {
        return $this->hasMany(Measurement::class);
    }

    public function defaultMeasurement(): HasOne
    {
        return $this->hasOne(Measurement::class)->where('is_default', true);
    }

    public function isDesigner(): bool
    {
        return $this->role === UserRole::Designer;
    }

    public function isClient(): bool
    {
        return $this->role === UserRole::Client;
    }
}
