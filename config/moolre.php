<?php

declare(strict_types=1);

return [
    'api_user' => env('MOOLRE_API_USER', ''),
    'public_key' => env('MOOLRE_PUBLIC_KEY', ''),
    'secret_key' => env('MOOLRE_SECRET_KEY', ''),
    'account_number' => env('MOOLRE_ACCOUNT_NUMBER', ''),
    'webhook_secret' => env('MOOLRE_WEBHOOK_SECRET', ''),
    'base_url' => env('MOOLRE_BASE_URL', 'https://api.moolre.com'),
    'currency' => 'GHS',

    // MoMo channel codes for direct payment initiation
    'channels' => [
        'momo_mtn' => '13',
        'momo_vodafone' => '16',      // Telecel (formerly Vodafone)
        'momo_airteltigo' => '15',     // AT (AirtelTigo)
    ],

    // Channel codes for the /open/transact/validate endpoint
    // (phone-name verification on wallet add). Distinct from the
    // payment-initiation and transfer schemes above; do not unify.
    // 2 (Bank Transfer) requires `sublistid` and is wallet-bank-only,
    // which Nidlo does not support yet.
    'validation_channels' => [
        'mtn' => '1',
        'telecel' => '6',
        'at' => '7',
    ],
];
