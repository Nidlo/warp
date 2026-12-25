<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\AtelierPermission;
use App\Enums\DefaultAtelierRole;
use Bavix\Wallet\Interfaces\Wallet;
use Bavix\Wallet\Traits\HasWallet;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Spatie\Sluggable\HasSlug;
use Spatie\Sluggable\SlugOptions;

/**
 * An atelier. It holds its own wallet: payments for its orders are
 * credited here and paid out to its own payout account.
 */
class Organization extends Model implements Wallet
{
    use HasFactory, HasSlug, HasUuids, HasWallet, SoftDeletes;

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

    /** The owner may do everything; a member only what their role allows. */
    public function allows(User $user, AtelierPermission $permission): bool
    {
        if ($this->isOwnedBy($user)) {
            return true;
        }

        $role = AtelierRole::query()
            ->whereIn('id', $this->members()->where('user_id', $user->id)->select('atelier_role_id'))
            ->first();

        return $role !== null && $role->allows($permission);
    }

    public function isOwnedBy(User $user): bool
    {
        return (string) $this->owner_id === (string) $user->id;
    }

    public function hasMember(User $user): bool
    {
        return $this->isOwnedBy($user) || $this->members()->where('user_id', $user->id)->exists();
    }

    /** @return HasMany<Order, $this> */
    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }

    /** @return HasMany<WalletAccount, $this> */
    public function walletAccounts(): HasMany
    {
        return $this->hasMany(WalletAccount::class);
    }

    /** @return HasOne<WalletAccount, $this> */
    public function primaryWalletAccount(): HasOne
    {
        return $this->hasOne(WalletAccount::class)
            ->where('is_primary', true)
            ->where('is_verified', true);
    }
}
