<?php

declare(strict_types=1);

return [
    /*
    | Addresses allowed to open the admin panel: single IPs or CIDR ranges,
    | comma-separated. Empty means no restriction.
    */
    'allowed_ips' => array_values(array_filter(array_map(
        'trim',
        explode(',', (string) env('ADMIN_ALLOWED_IPS', '')),
    ))),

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

    /*
    |--------------------------------------------------------------------------
    | Bootstrap super-admin
    |--------------------------------------------------------------------------
    |
    | InitialSuperAdminSeeder reads these to provision the first admin account
    | on a fresh deployment. Values flow env -> this file -> seeder via
    | config(), NEVER env() directly. Reason: once `php artisan config:cache`
    | has run (every production deploy does), Laravel stops loading .env for
    | the rest of the bootstrap cycle. env() calls outside config files return
    | null after that point. Going through config() means the env value is
    | snapshotted at config:cache time, so the seeder sees the right values
    | whether or not the cache exists.
    |
    | Workflow on a fresh server:
    |   1. Set INITIAL_ADMIN_EMAIL + INITIAL_ADMIN_PASSWORD in .env
    |   2. `make recache`
    |   3. `php artisan db:seed --class=InitialSuperAdminSeeder --force`
    |   4. Log in to /admin
    |   5. Remove INITIAL_ADMIN_* from .env and `make recache` again so the
    |      bootstrap credentials are not sitting as a static secret
    |
    | Re-running the seeder later with a DIFFERENT email promotes that user
    | to super-admin without demoting whoever else holds the role. The
    | seeder is idempotent per-email, not per-role.
    |
    */
    'bootstrap' => [
        'email' => env('INITIAL_ADMIN_EMAIL'),
        'password' => env('INITIAL_ADMIN_PASSWORD'),

        // Opt-in: reset the bootstrap user's password to the configured
        // value on every re-seed. Default false because silent password
        // changes are a footgun. Set true ONLY for the single re-seed where
        // you want to rotate, then unset and `make recache`.
        'reset_password' => (bool) env('INITIAL_ADMIN_RESET_PASSWORD', false),
    ],
];
