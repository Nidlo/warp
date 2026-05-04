<?php

declare(strict_types=1);

return [
    /*
    |--------------------------------------------------------------------------
    | Provider dashboard deep-links
    |--------------------------------------------------------------------------
    |
    | URL templates used by the Filament admin "Open in provider dashboard"
    | actions. The placeholder `:reference` is replaced with the payment's
    | gateway_reference at click time. Env-overridable so staging can point at
    | sandbox dashboards without code changes.
    |
    */

    'provider_dashboard_urls' => [
        'moolre' => env('ADMIN_MOOLRE_DASHBOARD_URL', 'https://dashboard.moolre.com/transactions?reference=:reference'),
        'paystack' => env('ADMIN_PAYSTACK_DASHBOARD_URL', 'https://dashboard.paystack.com/#/transactions?search=:reference'),
    ],
];
