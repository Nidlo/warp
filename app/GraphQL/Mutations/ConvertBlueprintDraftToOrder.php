<?php

declare(strict_types=1);

namespace App\GraphQL\Mutations;

use App\Models\BlueprintDraft;
use App\Models\Order;
use App\Services\Blueprint\BlueprintDraftService;
use Illuminate\Support\Facades\Auth;

final readonly class ConvertBlueprintDraftToOrder
{
    public function __construct(
        private BlueprintDraftService $drafts,
    ) {}

    /**
     * @param  array{draftId: string}  $args
     */
    public function __invoke(mixed $root, array $args): Order
    {
        $draft = BlueprintDraft::findOrFail($args['draftId']);

        return $this->drafts->convert($draft, Auth::user());
    }
}
