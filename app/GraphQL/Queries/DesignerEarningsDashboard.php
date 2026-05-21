<?php

declare(strict_types=1);

namespace App\GraphQL\Queries;

use App\Models\Payout;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;

/**
 * Designer dashboard earnings panel.
 *
 * Returns three windowed summaries plus the 5 most-recent payout rows
 * in a single round-trip so the dashboard doesn't have to fire three
 * parallel myEarningsSummary calls + a separate transaction query.
 *
 * One DB fetch (all payouts for this designer, newest first); the
 * windowing is in-memory because payout volume per designer is small
 * (low hundreds at most through the beta). When that assumption breaks
 * we'll move the windowing into SQL with three subqueries; not before.
 */
class DesignerEarningsDashboard
{
    /**
     * @return array<string, mixed>
     */
    public function __invoke(): array
    {
        $now = Carbon::now();
        $thisMonthStart = $now->copy()->startOfMonth();
        $last30Start = $now->copy()->subDays(30);

        $payouts = Payout::query()
            ->where('designer_id', Auth::id())
            ->orderByDesc('created_at')
            ->get();

        $thisMonth = $payouts->filter(
            fn (Payout $p) => $p->created_at !== null && $p->created_at->greaterThanOrEqualTo($thisMonthStart),
        )->values();

        $last30Days = $payouts->filter(
            fn (Payout $p) => $p->created_at !== null && $p->created_at->greaterThanOrEqualTo($last30Start),
        )->values();

        return [
            'thisMonth' => MyEarningsSummary::summarize($thisMonth, includeBreakdown: false),
            'last30Days' => MyEarningsSummary::summarize($last30Days, includeBreakdown: false),
            'allTime' => MyEarningsSummary::summarize($payouts, includeBreakdown: false),
            'recent' => $payouts
                ->take(5)
                ->map(MyEarningsSummary::payoutToBreakdownRow(...))
                ->values()
                ->all(),
        ];
    }
}
