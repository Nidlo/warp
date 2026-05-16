<?php

declare(strict_types=1);

namespace App\GraphQL\Mutations;

use App\Models\BlueprintDraft;
use App\Services\Blueprint\BlueprintDraftService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

final readonly class CloseBlueprintDraft
{
    public function __construct(
        private BlueprintDraftService $drafts,
    ) {}

    /**
     * @param  array{draftId: string, action: string}  $args
     */
    public function __invoke(mixed $root, array $args): BlueprintDraft
    {
        $draft = BlueprintDraft::findOrFail($args['draftId']);
        $actor = Auth::user();

        return match ($args['action']) {
            'withdraw' => $this->drafts->withdraw($draft, $actor),
            'decline' => $this->drafts->decline($draft, $actor),
            default => throw ValidationException::withMessages([
                'action' => ['Action must be "withdraw" or "decline".'],
            ]),
        };
    }
}
