<?php

declare(strict_types=1);

namespace App\GraphQL\Mutations;

use App\Models\BlueprintDraft;
use App\Services\Blueprint\BlueprintDraftService;
use Illuminate\Support\Facades\Auth;

final readonly class AcceptBlueprintDraft
{
    public function __construct(
        private BlueprintDraftService $drafts,
    ) {}

    /**
     * @param  array{draftId: string}  $args
     */
    public function __invoke(mixed $root, array $args): BlueprintDraft
    {
        $draft = BlueprintDraft::findOrFail($args['draftId']);

        return $this->drafts->accept($draft, Auth::user());
    }
}
