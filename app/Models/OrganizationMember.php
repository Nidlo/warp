<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\MemberAvailability;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property list<string>|null $skills
 * @property MemberAvailability|null $availability
 * @property \Illuminate\Support\Carbon|null $away_until
 */
class OrganizationMember extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'organization_members';

    /** @var array<string, mixed> */
    protected $attributes = ['availability' => 'available'];

    protected $fillable = [
        'organization_id',
        'user_id',
        'atelier_role_id',
        'joined_at',
        'skills',
        'availability',
        'away_until',
    ];

    protected function casts(): array
    {
        return [
            'joined_at' => 'datetime',
            'skills' => 'array',
            'availability' => MemberAvailability::class,
            'away_until' => 'date',
        ];
    }

    /** Away ends once its return date has passed. */
    public function currentAvailability(): MemberAvailability
    {
        if ($this->availability === MemberAvailability::Away && ($this->away_until === null || $this->away_until->lt(today()))) {
            return MemberAvailability::Available;
        }

        return $this->availability ?? MemberAvailability::Available;
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function atelierRole(): BelongsTo
    {
        return $this->belongsTo(AtelierRole::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
