<?php

declare(strict_types=1);

return [
    /*
    |--------------------------------------------------------------------------
    | Platform Commission Rate
    |--------------------------------------------------------------------------
    |
    | Default platform fee as a percentage of the payment amount.
    | Example: 10 means 10% commission. Stored as integer percentage.
    | Can be overridden per-designer via the platform_fee_overrides table.
    |
    */
    'default_rate' => (int) env('PLATFORM_FEE_RATE', 10),

    /*
    |--------------------------------------------------------------------------
    | Minimum Fee (in pesewas)
    |--------------------------------------------------------------------------
    |
    | Minimum platform fee per transaction in pesewas.
    | Even if the percentage calculates to less, this is the floor.
    |
    */
    'minimum_fee' => (int) env('PLATFORM_FEE_MINIMUM', 100), // 1 GHS

    /*
    |--------------------------------------------------------------------------
    | Auto-Payout
    |--------------------------------------------------------------------------
    |
    | Whether to automatically transfer funds to designers after payment.
    | If disabled, payouts must be triggered manually.
    |
    */
    'auto_payout' => (bool) env('AUTO_PAYOUT_ENABLED', true),
];
