<?php

declare(strict_types=1);

namespace App\GraphQL\Mutations;

use App\Models\BlueprintDraft;
use App\Services\Blueprint\BlueprintDraftService;
use Illuminate\Support\Facades\Auth;

final readonly class ReviseBlueprintDraft
{
    public function __construct(
        private BlueprintDraftService $drafts,
    ) {}

    /**
     * @param  array{input: array{draftId: string, blueprint: array<string, mixed>, budgetMin?: int, budgetMax?: int, proposedDeadline?: string, message?: string}}  $args
     */
    public function __invoke(mixed $root, array $args): BlueprintDraft
    {
        $input = $args['input'];
        $draft = BlueprintDraft::findOrFail($input['draftId']);

        return $this->drafts->revise(
            draft: $draft,
            actor: Auth::user(),
            blueprint: $input['blueprint'],
            budgetMin: isset($input['budgetMin']) ? (int) $input['budgetMin'] : null,
            budgetMax: isset($input['budgetMax']) ? (int) $input['budgetMax'] : null,
            proposedDeadline: $input['proposedDeadline'] ?? null,
            message: $input['message'] ?? null,
        );
    }
}
