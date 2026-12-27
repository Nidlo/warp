<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\OrderStatus;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One stage of a stage template.
 *
 * @property string $id
 * @property string $stage_template_id
 * @property string $name
 * @property int $position
 * @property OrderStatus $maps_to
 */
class StageTemplateStep extends Model
{
    use HasUuids;

    protected $fillable = [
        'stage_template_id',
        'name',
        'position',
        'maps_to',
    ];

    protected function casts(): array
    {
        return [
            'position' => 'integer',
            'maps_to' => OrderStatus::class,
        ];
    }

    protected function mapsToValue(): Attribute
    {
        return Attribute::get(fn (): string => $this->maps_to->value);
    }

    /** @return BelongsTo<StageTemplate, $this> */
    public function template(): BelongsTo
    {
        return $this->belongsTo(StageTemplate::class, 'stage_template_id');
    }
}
