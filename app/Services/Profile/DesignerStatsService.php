<?php

declare(strict_types=1);

namespace App\Services\Profile;

use App\Enums\OrderStatus;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\Order;
use App\Models\Review;

/**
 * Live-computed track-record metrics for a designer. The `designer_profiles`
 * table has matching denormalized columns but nothing in app code writes
 * them after the row is created, so every designer reads zero from them.
 * This service is the single source of truth at read time; the columns
 * stay for indexed sorting + the leaderboard backstop.
 */
final readonly class DesignerStatsService
{
    public function forUser(string $userId): DesignerStats
    {
        return new DesignerStats(
            ratingAvg: $this->ratingAvg($userId),
            totalReviews: $this->totalReviews($userId),
            ordersCompleted: $this->ordersCompleted($userId),
            activeOrders: $this->activeOrders($userId),
            onTimeRate: $this->onTimeRate($userId),
            responseTimeAvg: $this->responseTimeAvg($userId),
        );
    }

    private function ordersCompleted(string $userId): int
    {
        return Order::query()
            ->where('designer_id', $userId)
            ->where('status', OrderStatus::Delivered->value)
            ->count();
    }

    private function activeOrders(string $userId): int
    {
        return Order::query()
            ->where('designer_id', $userId)
            ->whereNotIn('status', [
                OrderStatus::Delivered->value,
                OrderStatus::Cancelled->value,
                OrderStatus::Declined->value,
            ])
            ->count();
    }

    /**
     * Fraction (0.0-1.0) of delivered orders whose `delivered_at` is at or
     * before the agreed `deadline`. Orders missing either timestamp are
     * excluded from both numerator and denominator. Mirrors the Filament
     * leaderboard so the two surfaces never disagree.
     */
    private function onTimeRate(string $userId): float
    {
        $delivered = Order::query()
            ->where('designer_id', $userId)
            ->where('status', OrderStatus::Delivered->value)
            ->whereNotNull('delivered_at')
            ->whereNotNull('deadline')
            ->get(['delivered_at', 'deadline']);

        if ($delivered->isEmpty()) {
            return 0.0;
        }

        // Larastan can't see Order's 'datetime' casts through a partial
        // select(), so it widens delivered_at / deadline to string. Cast
        // explicitly to Carbon for the comparison.
        $onTime = $delivered->filter(function (Order $o): bool {
            $deliveredAt = $o->delivered_at;
            $deadline = $o->deadline;
            if (! $deliveredAt instanceof \Illuminate\Support\Carbon
                || ! $deadline instanceof \Illuminate\Support\Carbon) {
                return false;
            }

            return $deliveredAt->lessThanOrEqualTo($deadline);
        })->count();

        return round($onTime / $delivered->count(), 4);
    }

    private function ratingAvg(string $userId): float
    {
        $avg = Review::query()
            ->where('designer_id', $userId)
            ->avg('rating');

        return $avg === null ? 0.0 : round((float) $avg, 2);
    }

    private function totalReviews(string $userId): int
    {
        return Review::query()->where('designer_id', $userId)->count();
    }

    /**
     * Average minutes between the FIRST non-designer message in a
     * conversation and the designer's FIRST reply after it. Conversations
     * the designer initiated (or never answered) are skipped. Returns null
     * when there's nothing to average so the FE can render "-" instead of
     * a misleading "0h".
     */
    private function responseTimeAvg(string $userId): ?int
    {
        $conversationIds = Conversation::query()
            ->where('designer_id', $userId)
            ->pluck('id');

        if ($conversationIds->isEmpty()) {
            return null;
        }

        $deltas = [];
        foreach ($conversationIds as $cid) {
            $messages = Message::query()
                ->where('conversation_id', $cid)
                ->orderBy('created_at')
                ->get(['sender_id', 'created_at']);

            $clientFirst = $messages->first(
                fn (Message $m) => $m->sender_id !== $userId
            );
            if ($clientFirst === null) {
                continue;
            }

            $designerReply = $messages->first(
                fn (Message $m) => $m->sender_id === $userId
                    && $m->created_at->greaterThan($clientFirst->created_at)
            );
            if ($designerReply === null) {
                continue;
            }

            $deltas[] = $clientFirst->created_at
                ->diffInMinutes($designerReply->created_at);
        }

        if ($deltas === []) {
            return null;
        }

        return (int) round(array_sum($deltas) / count($deltas));
    }
}
