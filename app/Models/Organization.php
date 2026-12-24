<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\DefaultAtelierRole;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Spatie\Sluggable\HasSlug;
use Spatie\Sluggable\SlugOptions;

class Organization extends Model
{
    use HasFactory, HasSlug, HasUuids, SoftDeletes;

    protected $fillable = [
        'name',
        'description',
        'logo_url',
        'logo_public_id',
        'city',
        'country_code',
        'owner_id',
    ];

    public function getSlugOptions(): SlugOptions
    {
        return SlugOptions::create()
            ->generateSlugsFrom('name')
            ->saveSlugsTo('slug')
            ->slugsShouldBeNoLongerThan(120);
    }

    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id');
    }

    public function members(): HasMany
    {
        return $this->hasMany(OrganizationMember::class);
    }

    public function roles(): HasMany
    {
        return $this->hasMany(AtelierRole::class);
    }

    public function defaultRole(DefaultAtelierRole $key): AtelierRole
    {
        return $this->roles()->where('default_key', $key->value)->firstOrFail();
    }

    public function isOwnedBy(User $user): bool
    {
        return (string) $this->owner_id === (string) $user->id;
    }

    public function hasMember(User $user): bool
    {
        return $this->isOwnedBy($user) || $this->members()->where('user_id', $user->id)->exists();
    }
}
