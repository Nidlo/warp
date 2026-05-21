<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\BlueprintDraftStatus;
use App\Enums\DraftParty;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * A pre-order garment-design spec exchanged between a client and a
 * designer before it commits to an Order. Either side can originate it;
 * both revise it back and forth (history in blueprint_draft_revisions);
 * once accepted it converts into a pending Order via BlueprintDraftService.
 *
 * @property string $id
 * @property string $initiator_id
 * @property DraftParty $initiator_role
 * @property string $client_id
 * @property string $designer_id
 * @property array<string, mixed> $blueprint
 * @property int|null $budget_min
 * @property int|null $budget_max
 * @property \Illuminate\Support\Carbon|null $proposed_deadline
 * @property BlueprintDraftStatus $status
 * @property DraftParty $current_turn
 * @property string|null $converted_order_id
 * @property string|null $paused_from_order_id
 * @property-read \Illuminate\Database\Eloquent\Collection<int, BlueprintDraftRevision> $revisions
 */
class BlueprintDraft extends Model
{
    use HasFactory, HasUuids, SoftDeletes;

    protected $fillable = [
        'initiator_id',
        'initiator_role',
        'client_id',
        'designer_id',
        'blueprint',
        'budget_min',
        'budget_max',
        'proposed_deadline',
        'status',
        'current_turn',
        'converted_order_id',
        'paused_from_order_id',
    ];

    protected function casts(): array
    {
        return [
            'blueprint' => 'array',
            'budget_min' => 'integer',
            'budget_max' => 'integer',
            'proposed_deadline' => 'date',
            'status' => BlueprintDraftStatus::class,
            'initiator_role' => DraftParty::class,
            'current_turn' => DraftParty::class,
        ];
    }

    public function initiator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'initiator_id');
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(User::class, 'client_id');
    }

    public function designer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'designer_id');
    }

    public function convertedOrder(): BelongsTo
    {
        return $this->belongsTo(Order::class, 'converted_order_id');
    }

    public function pausedFromOrder(): BelongsTo
    {
        return $this->belongsTo(Order::class, 'paused_from_order_id');
    }

    // String projections for GraphQL. Lighthouse's String! serializer
    // cannot coerce a backed PHP enum directly; the schema fields point
    // at these accessors via @rename so the wire value is the enum's
    // backing string (same pattern OrderType uses for `status`).
    protected function statusValue(): Attribute
    {
        return Attribute::get(function (): string {
            /** @var BlueprintDraftStatus $status */
            $status = $this->status;

            return $status->value;
        });
    }

    protected function initiatorRoleValue(): Attribute
    {
        return Attribute::get(function (): string {
            /** @var DraftParty $role */
            $role = $this->initiator_role;

            return $role->value;
        });
    }

    protected function currentTurnValue(): Attribute
    {
        return Attribute::get(function (): string {
            /** @var DraftParty $turn */
            $turn = $this->current_turn;

            return $turn->value;
        });
    }

    public function revisions(): HasMany
    {
        return $this->hasMany(BlueprintDraftRevision::class)->orderBy('created_at');
    }

    /**
     * Resolve which party a given user id is on this draft, or null if the
     * user is neither the client nor the designer (i.e. not authorized).
     */
    public function partyFor(string $userId): ?DraftParty
    {
        return match (true) {
            (string) $this->client_id === $userId => DraftParty::Client,
            (string) $this->designer_id === $userId => DraftParty::Designer,
            default => null,
        };
    }
}
