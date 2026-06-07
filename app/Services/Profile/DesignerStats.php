<?php

declare(strict_types=1);

namespace App\Services\Profile;

/**
 * Track-record snapshot for a single designer.
 *
 * `onTimeRate` is a 0.0-1.0 float (the leaderboard's existing convention);
 * callers wanting a percentage multiply by 100. `responseTimeAvg` is in
 * minutes (the unit the existing FE already assumes) and is null when the
 * designer has no measurable reply yet, so the tile can render "-" instead
 * of a misleading "0h". `avgTurnaroundDays` is the mean creation-to-Ready
 * lifecycle length in days, null when there are no finished orders to average.
 */
final readonly class DesignerStats
{
    public function __construct(
        public float $ratingAvg,
        public int $totalReviews,
        public int $ordersCompleted,
        public int $activeOrders,
        public float $onTimeRate,
        public ?int $responseTimeAvg,
        public ?float $avgTurnaroundDays = null,
    ) {}

    public static function zeros(): self
    {
        return new self(0.0, 0, 0, 0, 0.0, null, null);
    }
}
