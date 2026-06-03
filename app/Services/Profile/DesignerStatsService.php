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

    /**
     * Orders the designer has finished. Ready counts because the
     * garment is done; the client confirmation is the client's move,
     * not designer work. Internal walk-in orders flow straight to
     * Delivered via the designer's own action and stay counted here.
     */
    private const COMPLETED_STATUSES = [
        OrderStatus::Ready,
        OrderStatus::Delivered,
    ];

    /**
     * Orders the designer is ACTIVELY working on - Confirmed up to (and
     * including) Finishing. Pending is excluded because the designer
     * hasn't accepted yet, and Paused is excluded because work is on
     * hold and shouldn't count toward an in-flight workload tile.
     * Cancelled / Declined / Ready / Delivered are naturally excluded
     * by the whitelist.
     */
    private const IN_PROGRESS_STATUSES = [
        OrderStatus::Confirmed,
        OrderStatus::FabricReady,
        OrderStatus::Cutting,
        OrderStatus::Sewing,
        OrderStatus::Finishing,
    ];

    private function ordersCompleted(string $userId): int
    {
        return Order::query()
            ->where('designer_id', $userId)
            ->whereIn('status', array_map(
                fn (OrderStatus $s) => $s->value,
                self::COMPLETED_STATUSES,
            ))
            ->count();
    }

    private function activeOrders(string $userId): int
    {
        return Order::query()
            ->where('designer_id', $userId)
            ->whereIn('status', array_map(
                fn (OrderStatus $s) => $s->value,
                self::IN_PROGRESS_STATUSES,
            ))
            ->count();
    }

    /**
     * Fraction (0.0-1.0) of finished orders whose `ready_at` is at or
     * before the agreed `deadline`. Measures the DESIGNER's punctuality
     * on their part of the work (Confirmed to Ready), not when the
     * client got around to confirming receipt.
     *
     * Status filter is a whitelist of [Ready, Delivered], so Cancelled,
     * Declined and Paused orders never appear in the denominator -
     * dropouts and on-hold work can't drag the rate down. Orders
     * missing either timestamp are excluded from both numerator and
     * denominator. Mirrored in the Filament leaderboard.
     */
    private function onTimeRate(string $userId): float
    {
        $finished = Order::query()
            ->where('designer_id', $userId)
            ->whereIn('status', array_map(
                fn (OrderStatus $s) => $s->value,
                self::COMPLETED_STATUSES,
            ))
            ->whereNotNull('ready_at')
            ->whereNotNull('deadline')
            ->get(['ready_at', 'deadline']);

        if ($finished->isEmpty()) {
            return 0.0;
        }

        // Larastan can't see Order's 'datetime' casts through a partial
        // select(), so it widens ready_at / deadline to string. Cast
        // explicitly to Carbon for the comparison.
        $onTime = $finished->filter(function (Order $o): bool {
            $readyAt = $o->ready_at;
            $deadline = $o->deadline;
            if (! $readyAt instanceof \Illuminate\Support\Carbon
                || ! $deadline instanceof \Illuminate\Support\Carbon) {
                return false;
            }

            return $readyAt->lessThanOrEqualTo($deadline);
        })->count();

        return round($onTime / $finished->count(), 4);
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
