<?php

declare(strict_types=1);

namespace App\GraphQL\Mutations;

use App\Enums\DraftParty;
use App\Models\BlueprintDraft;
use App\Services\Blueprint\BlueprintDraftService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

final readonly class CreateBlueprintDraft
{
    public function __construct(
        private BlueprintDraftService $drafts,
    ) {}

    /**
     * @param  array{input: array{counterpartyId: string, initiatorRole: string, blueprint: array<string, mixed>, budgetMin?: int, budgetMax?: int, proposedDeadline?: string, message?: string}}  $args
     */
    public function __invoke(mixed $root, array $args): BlueprintDraft
    {
        $input = $args['input'];

        $role = DraftParty::tryFrom($input['initiatorRole']);
        if ($role === null) {
            throw ValidationException::withMessages([
                'initiatorRole' => ['Role must be "client" or "designer".'],
            ]);
        }

        return $this->drafts->create(
            initiator: Auth::user(),
            initiatorRole: $role,
            counterpartyId: $input['counterpartyId'],
            blueprint: $input['blueprint'],
            budgetMin: isset($input['budgetMin']) ? (int) $input['budgetMin'] : null,
            budgetMax: isset($input['budgetMax']) ? (int) $input['budgetMax'] : null,
            proposedDeadline: $input['proposedDeadline'] ?? null,
            message: $input['message'] ?? null,
        );
    }
}
