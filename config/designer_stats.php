<?php

declare(strict_types=1);

return [
    /*
    |--------------------------------------------------------------------------
    | On-time delivery scoring
    |--------------------------------------------------------------------------
    |
    | The public on-time rate is deliberately forgiving so a single slip or a
    | thin track record never tanks a designer's visibility. Two levers:
    |
    | - grace_hours: an order still counts as "on time" if the designer marked
    |   it Ready within this many hours AFTER the agreed deadline. Absorbs minor
    |   slips (traffic, a late fabric delivery) that aren't real reliability
    |   problems.
    | - min_orders_for_rate: below this many qualifying completed orders the
    |   public rate shows a clean 100% instead of a noisy fraction. A new
    |   designer with one early order shouldn't be branded by a 0%/50% sample.
    |
    */
    'on_time' => [
        'grace_hours' => (int) env('DESIGNER_ON_TIME_GRACE_HOURS', 48),
        'min_orders_for_rate' => (int) env('DESIGNER_ON_TIME_MIN_ORDERS', 5),
    ],

    /*
    |--------------------------------------------------------------------------
    | Performance review flag (internal only)
    |--------------------------------------------------------------------------
    |
    | Raised for ops when a designer's on-time rate is genuinely poor over a
    | meaningful sample, so the designer network can be audited. Never exposed
    | to clients or in the public GraphQL schema. Tunable so the bar can move
    | as the network matures.
    |
    | - min_orders: don't flag until the designer has at least this many
    |   qualifying completed orders (avoids false alarms on newcomers).
    | - on_time_threshold: flag when the (grace-adjusted) on-time rate is below
    |   this fraction. 0.60 = below 60% on time.
    |
    */
    'performance_flag' => [
        'min_orders' => (int) env('DESIGNER_FLAG_MIN_ORDERS', 10),
        'on_time_threshold' => (float) env('DESIGNER_FLAG_ON_TIME_THRESHOLD', 0.60),
    ],
];
