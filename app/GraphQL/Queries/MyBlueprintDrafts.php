<?php

declare(strict_types=1);

namespace App\GraphQL\Queries;

use App\Enums\BlueprintDraftStatus;
use App\Models\BlueprintDraft;
use Illuminate\Support\Facades\Auth;

final readonly class MyBlueprintDrafts
{
    /**
     * @param  array{status?: string}  $args
     * @return \Illuminate\Database\Eloquent\Collection<int, BlueprintDraft>
     */
    public function __invoke(mixed $root, array $args): \Illuminate\Database\Eloquent\Collection
    {
        $userId = Auth::id();

        $query = BlueprintDraft::query()
            ->where(function ($q) use ($userId) {
                $q->where('client_id', $userId)
                    ->orWhere('designer_id', $userId);
            })
            ->with(['client', 'designer', 'initiator'])
            ->orderByDesc('updated_at');

        if (! empty($args['status'])) {
            $status = BlueprintDraftStatus::tryFrom($args['status']);
            if ($status !== null) {
                $query->where('status', $status);
            }
        }

        return $query->get();
    }
}
