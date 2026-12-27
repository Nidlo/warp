<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A designer's or an atelier's own production stages. Exactly one of
 * user_id and organization_id is set.
 *
 * @property string $id
 * @property string|null $user_id
 * @property string|null $organization_id
 * @property string $name
 * @property bool $is_default
 */
class StageTemplate extends Model
{
    use HasUuids;

    protected $fillable = [
        'user_id',
        'organization_id',
        'name',
        'is_default',
    ];

    protected function casts(): array
    {
        return [
            'is_default' => 'boolean',
        ];
    }

    /** @return HasMany<StageTemplateStep, $this> */
    public function steps(): HasMany
    {
        return $this->hasMany(StageTemplateStep::class)->orderBy('position');
    }
}
