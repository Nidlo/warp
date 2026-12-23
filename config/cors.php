<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Cross-Origin Resource Sharing (CORS) Configuration
    |--------------------------------------------------------------------------
    |
    | Origins are env-driven CSVs so staging / prod / admin / Vercel preview
    | deploys can each ship their own allowlist without code changes.
    | Patterns are full regex (without delimiters) - used for Vercel preview
    | hostnames like `nidlo-frontend-<hash>.vercel.app`. Falls back to the
    | legacy single FRONTEND_URL when CORS_ALLOWED_ORIGINS is unset so dev
    | environments still work out of the box.
    |
    | To learn more: https://developer.mozilla.org/en-US/docs/Web/HTTP/CORS
    |
    */

    'paths' => ['api/*', 'graphql', 'broadcasting/*', 'sanctum/csrf-cookie'],

    'allowed_methods' => ['GET', 'POST', 'OPTIONS'],

    'allowed_origins' => array_values(array_filter(array_map(
        'trim',
        explode(',', (string) env(
            'CORS_ALLOWED_ORIGINS',
            (string) env('FRONTEND_URL', 'http://localhost:3000'),
        )),
    ))),

    'allowed_origins_patterns' => array_values(array_filter(array_map(
        'trim',
        explode(',', (string) env('CORS_ALLOWED_ORIGINS_PATTERNS', '')),
    ))),

    'allowed_headers' => ['Content-Type', 'X-Requested-With', 'Authorization', 'Accept', 'X-XSRF-TOKEN', 'X-Nidlo-Context'],

    'exposed_headers' => [],

    'max_age' => 7200,

    'supports_credentials' => true,

];
