<?php

declare(strict_types=1);

use App\Models\Conversation;
use App\Models\Order;
use Illuminate\Support\Facades\Broadcast;

Broadcast::channel('App.Models.User.{id}', function ($user, $id) {
    return (int) $user->id === (int) $id;
});

Broadcast::channel('conversation.{conversationId}', function ($user, string $conversationId) {
    $conversation = Conversation::find($conversationId);

    return $conversation?->isParticipant($user) ?? false;
});

Broadcast::channel('user.{userId}', function ($user, string $userId) {
    return $user->id === $userId;
});

Broadcast::channel('order.{orderId}', function ($user, string $orderId) {
    $order = Order::find($orderId);

    return $order && ($order->client_id === $user->id || $order->designer_id === $user->id);
});
