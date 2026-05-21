<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\DraftParty;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Append-only snapshot of a blueprint draft at one point in the
 * back-and-forth. One row per create / revise. Never updated or deleted;
 * the timeline IS the negotiation record.
 */
class BlueprintDraftRevision extends Model
{
    use HasFactory, HasUuids;

    public const UPDATED_AT = null;

    protected $fillable = [
        'blueprint_draft_id',
        'author_id',
        'author_role',
        'blueprint',
        'budget_min',
        'budget_max',
        'proposed_deadline',
        'message',
    ];

    protected function casts(): array
    {
        return [
            'blueprint' => 'array',
            'budget_min' => 'integer',
            'budget_max' => 'integer',
            'proposed_deadline' => 'date',
            'author_role' => DraftParty::class,
        ];
    }

    public function draft(): BelongsTo
    {
        return $this->belongsTo(BlueprintDraft::class, 'blueprint_draft_id');
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'author_id');
    }

    // String projection so Lighthouse can serialise the backed enum
    // via the schema field BlueprintDraftRevisionType.authorRole.
    protected function authorRoleValue(): Attribute
    {
        return Attribute::get(function (): string {
            /** @var DraftParty $role */
            $role = $this->author_role;

            return $role->value;
        });
    }
}
