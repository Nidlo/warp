<?php

declare(strict_types=1);

namespace App\GraphQL\Queries;

use App\Models\Conversation;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

final readonly class ConversationMessages
{
    /**
     * @param  array{conversationId: string, before?: string, first?: int}  $args
     * @return array{data: \Illuminate\Database\Eloquent\Collection, hasMore: bool, nextCursor: string|null}
     */
    public function __invoke(mixed $root, array $args): array
    {
        /** @var User $user */
        $user = Auth::user();

        $conversation = Conversation::find($args['conversationId']);
        if ($conversation === null) {
            throw ValidationException::withMessages([
                'conversationId' => ['Conversation not found.'],
            ]);
        }

        if (! $conversation->isParticipant($user)) {
            throw ValidationException::withMessages([
                'conversationId' => ['You are not a participant in this conversation.'],
            ]);
        }

        $first = $args['first'] ?? 50;
        $query = $conversation->messages()->visible()->with('sender');

        if (isset($args['before']) && $args['before'] !== null) {
            $query->where('created_at', '<', Carbon::parse($args['before']));
        }

        $messages = $query
            ->orderByDesc('created_at')
            ->limit($first + 1)
            ->get();

        $hasMore = $messages->count() > $first;

        if ($hasMore) {
            $messages = $messages->slice(0, $first)->values();
        }

        $nextCursor = $hasMore && $messages->isNotEmpty()
            ? $messages->last()->created_at->toISOString()
            : null;

        return [
            'data' => $messages,
            'hasMore' => $hasMore,
            'nextCursor' => $nextCursor,
        ];
    }
}
