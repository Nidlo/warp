<?php

declare(strict_types=1);

return [

    /*
    |--------------------------------------------------------------------------
    | Terms of Service version
    |--------------------------------------------------------------------------
    | Bump this string whenever T&C content changes (recommend ISO date or
    | semver). The value is stamped on `users.terms_accepted_version` at the
    | moment a user accepts so we can identify users sitting on stale
    | acceptance and gate them through a re-accept prompt.
    */
    'terms_version' => env('TERMS_VERSION', '2026-05-01'),

    /*
    |--------------------------------------------------------------------------
    | Privacy policy version
    |--------------------------------------------------------------------------
    | Reserved for future privacy-policy versioning. Mirror the same pattern
    | as `terms_version` once a `privacy_accepted_version` column lands.
    */
    'privacy_version' => env('PRIVACY_VERSION', '2026-05-01'),

    /*
    |--------------------------------------------------------------------------
    | AI photo consent version
    |--------------------------------------------------------------------------
    | Stamped on every `ai_photo_consents` row. Bump it whenever the consent
    | wording shown before an AI body scan changes, so each record shows
    | exactly which wording the user agreed to.
    */
    'ai_photo_consent_version' => env('AI_PHOTO_CONSENT_VERSION', '2026-12-11'),

];
