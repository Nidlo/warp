<?php

declare(strict_types=1);

namespace App\Services\Profile;

use App\Enums\ConversationKind;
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
            avgTurnaroundDays: $this->avgTurnaroundDays($userId),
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
            ->personal()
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
            ->personal()
            ->whereIn('status', array_map(
                fn (OrderStatus $s) => $s->value,
                self::IN_PROGRESS_STATUSES,
            ))
            ->count();
    }

    /**
     * Public-facing on-time rate (0.0-1.0), deliberately forgiving.
     *
     * Below `designer_stats.on_time.min_orders_for_rate` qualifying orders the
     * rate reads a clean 1.0 (100%) - a thin sample shouldn't brand a designer
     * with a noisy fraction that hurts their visibility. Once the sample is
     * meaningful, the grace-adjusted true rate takes over. See onTimeSample()
     * for how the fraction itself is computed.
     */
    private function onTimeRate(string $userId): float
    {
        $sample = $this->onTimeSample($userId);

        $minOrders = (int) config('designer_stats.on_time.min_orders_for_rate', 5);
        if ($sample['total'] < $minOrders) {
            return 1.0;
        }

        return round($sample['onTime'] / $sample['total'], 4);
    }

    /**
     * Raw on-time sample for a designer: how many finished orders are eligible
     * and how many of those met the deadline within the configured grace
     * window. This is the unforgiving truth (no cold-start masking) and is what
     * the internal performance flag is judged on.
     *
     * Eligible = status in [Ready, Delivered] with both `ready_at` and
     * `deadline` set, so Cancelled / Declined / Paused and orders without an
     * agreed deadline never enter the denominator. On time = the designer
     * marked it Ready at or before deadline + grace_hours. Mirrored in the
     * Filament leaderboard.
     *
     * @return array{total: int, onTime: int}
     */
    private function onTimeSample(string $userId): array
    {
        $finished = Order::query()
            ->where('designer_id', $userId)
            ->personal()
            ->whereIn('status', array_map(
                fn (OrderStatus $s) => $s->value,
                self::COMPLETED_STATUSES,
            ))
            ->whereNotNull('ready_at')
            ->whereNotNull('deadline')
            ->get(['ready_at', 'deadline']);

        $graceHours = (int) config('designer_stats.on_time.grace_hours', 48);

        // Larastan can't see Order's 'datetime' casts through a partial
        // select(), so it widens ready_at / deadline to string. Cast
        // explicitly to Carbon for the comparison.
        $onTime = $finished->filter(function (Order $o) use ($graceHours): bool {
            $readyAt = $o->ready_at;
            $deadline = $o->deadline;
            if (! $readyAt instanceof \Illuminate\Support\Carbon
                || ! $deadline instanceof \Illuminate\Support\Carbon) {
                return false;
            }

            return $readyAt->lessThanOrEqualTo($deadline->copy()->addHours($graceHours));
        })->count();

        return ['total' => $finished->count(), 'onTime' => $onTime];
    }

    /**
     * Reason string for raising an internal performance-review flag, or null
     * when the designer is in good standing. A designer is flagged only once
     * the grace-adjusted on-time rate falls below
     * `designer_stats.performance_flag.on_time_threshold` over at least
     * `designer_stats.performance_flag.min_orders` qualifying orders - never on
     * a thin sample. Intended for ops triage; not exposed to clients.
     */
    public function performanceFlagReason(string $userId): ?string
    {
        $sample = $this->onTimeSample($userId);

        $minOrders = (int) config('designer_stats.performance_flag.min_orders', 10);
        if ($sample['total'] < $minOrders) {
            return null;
        }

        $threshold = (float) config('designer_stats.performance_flag.on_time_threshold', 0.60);
        $rate = $sample['onTime'] / $sample['total'];
        if ($rate >= $threshold) {
            return null;
        }

        return sprintf(
            'On-time %s%% over %d completed orders (below %s%% threshold)',
            round($rate * 100, 1),
            $sample['total'],
            round($threshold * 100),
        );
    }

    /**
     * Average lifecycle duration in days from order creation to the designer
     * marking it Ready, across finished orders. Answers "how long do this
     * designer's orders take start to finish". Null when there's nothing to
     * average so the UI can render "-" instead of "0 days".
     */
    private function avgTurnaroundDays(string $userId): ?float
    {
        $finished = Order::query()
            ->where('designer_id', $userId)
            ->personal()
            ->whereIn('status', array_map(
                fn (OrderStatus $s) => $s->value,
                self::COMPLETED_STATUSES,
            ))
            ->whereNotNull('ready_at')
            ->get(['created_at', 'ready_at']);

        if ($finished->isEmpty()) {
            return null;
        }

        $totalDays = $finished->sum(function (Order $o): float {
            $created = $o->created_at;
            $readyAt = $o->ready_at;
            if (! $created instanceof \Illuminate\Support\Carbon
                || ! $readyAt instanceof \Illuminate\Support\Carbon) {
                return 0.0;
            }

            return $created->diffInDays($readyAt, true);
        });

        return round($totalDays / $finished->count(), 1);
    }

    private function ratingAvg(string $userId): float
    {
        $avg = Review::query()
            ->where('designer_id', $userId)
            ->personal()
            ->avg('rating');

        return $avg === null ? 0.0 : round((float) $avg, 2);
    }

    private function totalReviews(string $userId): int
    {
        return Review::query()->where('designer_id', $userId)->personal()->count();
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
            ->where('kind', ConversationKind::Client->value)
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
