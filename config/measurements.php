<?php

declare(strict_types=1);

return [
    /*
    |--------------------------------------------------------------------------
    | Measurement photo storage disk
    |--------------------------------------------------------------------------
    |
    | Where AI-extracted body-scan photos persist. Body scans are sensitive
    | PII so the default keeps them on the local filesystem and out of any
    | third-party CDN. Flip this via env when Backblaze (or another disk)
    | is provisioned.
    |
    | Supported values:
    |   'local'    — Laravel local disk, served behind a signed authed route.
    |   'imagekit' — ImageKit CDN. URLs are stable but the asset leaves our
    |                control; only enable when there's an explicit business
    |                reason (e.g. on-the-fly transforms).
    |   's3'       — S3-compatible disk (Backblaze B2 in production). The
    |                resolver returns a short-lived signed URL each read.
    |
    */
    'photo_disk' => env('MEASUREMENTS_PHOTO_DISK', 'local'),

    /*
    | Lifetime (in minutes) of the signed URL the GraphQL resolver returns
    | for `photoUrl`, regardless of disk. Short-lived because body photos
    | shouldn't be hot-linkable.
    */
    'photo_signed_url_ttl_minutes' => env('MEASUREMENTS_PHOTO_TTL_MINUTES', 30),
];
