<?php

declare(strict_types=1);

$csv = static fn (string $value): array => array_values(array_filter(array_map('trim', explode(',', $value))));

return [
    /*
     * Days of outbound-message logs (SMS + email) to keep before the daily
     * `messaging:prune` command hard-deletes them. Admin can override this
     * at runtime via the `messaging.retention_days` system setting; this is
     * the fallback default. Minimum enforced at 1 day in code.
     */
    'retention_days' => (int) env('MESSAGING_RETENTION_DAYS', 30),

    /*
     * Channels tried, in order, when none of the channels a user enabled
     * for a category delivered the message.
     */
    'fallback_order' => $csv((string) env('MESSAGING_FALLBACK_ORDER', 'push,telegram,whatsapp,email,sms')),

    /*
     * Paid senders for a phone verification code, tried in order, when the
     * user can't verify through a free Telegram contact share or WhatsApp
     * message.
     */
    'verification_drivers' => $csv((string) env('MESSAGING_VERIFICATION_DRIVERS', 'whatsapp_auth_template,telegram_gateway,sms')),

    'telegram' => [
        'bot_token' => env('TELEGRAM_BOT_TOKEN'),
        'bot_username' => env('TELEGRAM_BOT_USERNAME'),
        'webhook_secret' => env('TELEGRAM_WEBHOOK_SECRET'),
        'gateway_token' => env('TELEGRAM_GATEWAY_TOKEN'),
    ],

    'whatsapp' => [
        'phone_number_id' => env('WHATSAPP_PHONE_NUMBER_ID'),
        'business_number' => env('WHATSAPP_BUSINESS_NUMBER'),
        'access_token' => env('WHATSAPP_ACCESS_TOKEN'),
        'app_secret' => env('WHATSAPP_APP_SECRET'),
        'verify_token' => env('WHATSAPP_VERIFY_TOKEN'),
        'waba_id' => env('WHATSAPP_WABA_ID'),
        'graph_version' => env('WHATSAPP_GRAPH_VERSION', 'v21.0'),

        /*
         * Meta-approved template names. Utility templates carry order and
         * payment updates outside the 24-hour service window; the
         * authentication template carries a fallback verification code.
         */
        'templates' => [
            'order_accepted' => ['name' => 'order_accepted', 'language' => 'en', 'category' => 'utility'],
            'order_stage_changed' => ['name' => 'order_stage_changed', 'language' => 'en', 'category' => 'utility'],
            'order_ready' => ['name' => 'order_ready', 'language' => 'en', 'category' => 'utility'],
            'payment_received' => ['name' => 'payment_received', 'language' => 'en', 'category' => 'utility'],
            'deadline_reminder' => ['name' => 'deadline_reminder', 'language' => 'en', 'category' => 'utility'],
            'verification_code' => ['name' => 'verification_code', 'language' => 'en', 'category' => 'authentication'],
        ],

        /*
         * Estimated cost per delivered message in micro-USD (1 USD =
         * 1,000,000), at Meta's "Rest of Africa" rate that Ghana bills on.
         * Service replies inside the 24-hour window are free.
         */
        'costs' => [
            'utility' => (int) env('WHATSAPP_COST_UTILITY', 4600),
            'authentication' => (int) env('WHATSAPP_COST_AUTHENTICATION', 4600),
            'marketing' => (int) env('WHATSAPP_COST_MARKETING', 25900),
            'service' => 0,
        ],
    ],

    'deep_link' => [
        'ttl_days' => (int) env('MESSAGING_DEEP_LINK_TTL_DAYS', 30),
    ],

    /*
     * Later work, off until built: WhatsApp coexistence on designers' own
     * numbers, the Messenger and Instagram inbox, and WhatsApp Flows.
     */
    'features' => [
        'whatsapp_coexistence' => (bool) env('FEATURE_WHATSAPP_COEXISTENCE', false),
        'meta_inbox' => (bool) env('FEATURE_META_INBOX', false),
        'whatsapp_flows' => (bool) env('FEATURE_WHATSAPP_FLOWS', false),
    ],
];
