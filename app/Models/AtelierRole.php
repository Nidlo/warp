<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\AtelierPermission;
use App\Enums\DefaultAtelierRole;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A role inside one atelier: a name and a list of permission keys. The
 * five default roles carry a default_key; custom roles leave it null.
 *
 * @property string $id
 * @property string $name
 * @property list<string>|null $permissions
 * @property DefaultAtelierRole|null $default_key
 */
class AtelierRole extends Model
{
    use HasUuids;

    protected $fillable = [
        'organization_id',
        'name',
        'permissions',
        'default_key',
    ];

    protected function casts(): array
    {
        return [
            'permissions' => 'array',
            'default_key' => DefaultAtelierRole::class,
        ];
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function members(): HasMany
    {
        return $this->hasMany(OrganizationMember::class);
    }

    public function allows(AtelierPermission $permission): bool
    {
        return in_array($permission->value, $this->permissions ?? [], true);
    }
}
