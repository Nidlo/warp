<?php

declare(strict_types=1);

namespace App\Models;

use Database\Factories\SavedProfileFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A designer or an atelier someone saved. Exactly one of the two is set.
 *
 * @property string $id
 * @property string $user_id
 * @property string|null $designer_id
 * @property string|null $organization_id
 */
class SavedProfile extends Model
{
    /** @use HasFactory<SavedProfileFactory> */
    use HasFactory, HasUuids;

    protected $fillable = [
        'user_id',
        'designer_id',
        'organization_id',
    ];

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<User, $this> */
    public function designer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'designer_id');
    }

    /** @return BelongsTo<Organization, $this> */
    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }
}
