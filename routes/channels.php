<?php

declare(strict_types=1);

use App\Enums\ConversationKind;
use App\Models\Conversation;
use App\Models\Order;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Cache;

/**
 * Channel-auth participants are cached for 60s. Each Reverb subscribe is
 * a separate HTTP request to `/broadcasting/auth`, and a typical page
 * (chat list + order tabs) fires 20+ subscribes - without caching, that's
 * 20+ DB roundtrips per page render. We cache only the participant
 * tuple `[client_id, designer_id]`, not the full model, so:
 *   - the cache value is two UUIDs (~80 bytes), trivially cheap
 *   - participant changes (rare on conversations, never on orders) take
 *     effect within 60s - acceptable for private beta
 *   - admin tooling flipping participants invalidates by deleting the key
 * (BE-NIDLO-RT-04 / BE-H12)
 */
if (! defined('CHANNEL_AUTH_CACHE_TTL')) {
    define('CHANNEL_AUTH_CACHE_TTL', 60);
}

Broadcast::channel('App.Models.User.{id}', function ($user, string $id) {
    return $user->id === $id;
});

Broadcast::channel('conversation.{conversationId}', function ($user, string $conversationId) {
    $participants = Cache::remember(
        "conv-auth:{$conversationId}",
        CHANNEL_AUTH_CACHE_TTL,
        function () use ($conversationId) {
            $row = Conversation::query()
                ->select(['id', 'kind', 'client_id', 'designer_id'])
                ->find($conversationId);

            return $row ? [$row->client_id, $row->designer_id, $row->kind_value] : null;
        },
    );

    // Team messages are delivered on each member's user channel instead, so
    // removing someone from the team cuts them off with no open subscription.
    if ($participants === null || ($participants[2] ?? null) === ConversationKind::Team->value) {
        return false;
    }

    return $user->id === $participants[0] || $user->id === $participants[1];
});

Broadcast::channel('user.{userId}', function ($user, string $userId) {
    return $user->id === $userId;
});

Broadcast::channel('order.{orderId}', function ($user, string $orderId) {
    $participants = Cache::remember(
        "order-auth:{$orderId}",
        CHANNEL_AUTH_CACHE_TTL,
        function () use ($orderId) {
            $row = Order::query()
                ->select(['id', 'client_id', 'designer_id'])
                ->find($orderId);

            return $row ? [$row->client_id, $row->designer_id] : null;
        },
    );

    if ($participants === null) {
        return false;
    }

    return $user->id === $participants[0] || $user->id === $participants[1];
});
