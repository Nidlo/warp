<?php

declare(strict_types=1);

namespace App\GraphQL\Queries;

use App\Models\BlueprintDraft;
use Illuminate\Support\Facades\Auth;

final readonly class BlueprintDraftDetail
{
    /**
     * @param  array{id: string}  $args
     */
    public function __invoke(mixed $root, array $args): ?BlueprintDraft
    {
        $draft = BlueprintDraft::with(['client', 'designer', 'initiator', 'revisions', 'convertedOrder'])
            ->find($args['id']);

        if ($draft === null) {
            return null;
        }

        // Only the two participants may read a draft. Non-participants get
        // null (not a 403) so a draft's existence isn't enumerable.
        if ($draft->partyFor((string) Auth::id()) === null) {
            return null;
        }

        return $draft;
    }
}
