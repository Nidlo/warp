<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    'arkesel' => [
        'api_key' => env('ARKESEL_API_KEY'),
        'sender_id' => env('ARKESEL_SENDER_ID', 'Nidlo'),
    ],

    'hubtel' => [
        'client_id' => env('HUBTEL_CLIENT_ID'),
        'client_secret' => env('HUBTEL_CLIENT_SECRET'),
        'sender_id' => env('HUBTEL_SENDER_ID', 'Nidlo'),
    ],

    'google' => [
        'client_id' => env('GOOGLE_CLIENT_ID'),
        'client_secret' => env('GOOGLE_CLIENT_SECRET'),
    ],

    'apple' => [
        'client_id' => env('APPLE_CLIENT_ID'),
        'team_id' => env('APPLE_TEAM_ID'),
        'key_id' => env('APPLE_KEY_ID'),
        'private_key' => env('APPLE_PRIVATE_KEY'),
    ],

    /*
    | BE-NIDLO-NOTIF-08 - Resend transactional email. Empty key in dev
    | makes ResendMailer no-op so the rest of the notification pipeline
    | (in-app, push, SMS) keeps working without a Resend account. The
    | production sender identity lives at noreply@<APP_DOMAIN> and must
    | match the DKIM-verified domain in Resend.
    */
    'resend' => [
        'key' => env('RESEND_API_KEY'),
        'from_address' => env('MAIL_FROM_ADDRESS', 'noreply@nidlo.test'),
        'from_name' => env('MAIL_FROM_NAME', 'Nidlo'),
    ],

    'brevo' => [
        'key' => env('BREVO_API_KEY'),
    ],

    'healthchecks' => [
        'scheduler_url' => env('HEALTHCHECKS_SCHEDULER_URL'),
    ],

    'fitscan' => [
        'url' => env('FITSCAN_URL', 'http://localhost:8008'),
        // Hosts the admin panel may point Fitscan at. Body photos and the
        // API key go to that host, so it can only be the service's own
        // machine (or an extra host listed here by ops).
        'allowed_hosts' => array_values(array_filter(array_map(
            'trim',
            explode(',', (string) env('FITSCAN_ALLOWED_HOSTS', '127.0.0.1,localhost'))
        ))),
        // First-time SMPL load + Claude validation can take 60-90s. The
        // previous 30s default killed legitimate scans mid-pipeline,
        // which then logged as "AI measurement service is currently
        // unavailable" while Fitscan was actually still working.
        'timeout' => (int) env('FITSCAN_TIMEOUT', 120),
        // FS-NIDLO-OPS-01 - shared secret for /api/v1/admin/* endpoints
        // (separate from the per-tenant X-API-Key). Must match
        // FITSCAN_ADMIN_API_KEY on the fitscan service side.
        'admin_api_key' => env('FITSCAN_ADMIN_API_KEY'),
        // Per-tenant key for the public /api/v1/* endpoints (measurement,
        // style classification). Issued from Fitscan's `/api/v1/keys/register`.
        'api_key' => env('FITSCAN_API_KEY'),
    ],

];
