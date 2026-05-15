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
    |   'local'    - Laravel local disk, served behind a signed authed route.
    |   'imagekit' - ImageKit CDN. URLs are stable but the asset leaves our
    |                control; only enable when there's an explicit business
    |                reason (e.g. on-the-fly transforms).
    |   's3'       - S3-compatible disk (Backblaze B2 in production). The
    |                resolver returns a short-lived signed URL each read.
    |
    */
    // Sprint 36 - when MEASUREMENTS_PHOTO_DISK is set, that wins.
    // Otherwise we auto-detect: if ImageKit credentials are configured
    // (production + staging are), upload there so the FE gets a stable
    // CDN URL the LandmarkOverlay can render on review. Falls back to
    // local on dev machines that haven't set up ImageKit yet. Set
    // MEASUREMENTS_PHOTO_DISK=local explicitly to opt out.
    'photo_disk' => env(
        'MEASUREMENTS_PHOTO_DISK',
        env('IMAGEKIT_URL_ENDPOINT') ? 'imagekit' : 'local',
    ),

    /*
    | Lifetime (in minutes) of the signed URL the GraphQL resolver returns
    | for `photoUrl`, regardless of disk. Short-lived because body photos
    | shouldn't be hot-linkable.
    */
    'photo_signed_url_ttl_minutes' => env('MEASUREMENTS_PHOTO_TTL_MINUTES', 30),

    /*
    |--------------------------------------------------------------------------
    | Orphan retention (days)
    |--------------------------------------------------------------------------
    |
    | How long an unclaimed walk-in measurement (user_id IS NULL with a
    | non-null pending_client_phone) stays on disk before the daily
    | `measurements:reap-unclaimed-orphans` scheduler entry soft-deletes
    | it via MeasurementService::delete (which wipes the body-data PII
    | and clears photo references first).
    |
    | 90 days is the default - gives a walk-in 3 months to sign up,
    | matches the soft-deleted-user recovery window already in the
    | codebase, and stays well inside ISO 27001 retention norms for
    | body-shape PII. Override via MEASUREMENT_ORPHAN_RETENTION_DAYS
    | for staging/dev.
    */
    'orphan_retention_days' => (int) env('MEASUREMENT_ORPHAN_RETENTION_DAYS', 90),

    /*
    |--------------------------------------------------------------------------
    | Soft-delete hard-purge window (days)
    |--------------------------------------------------------------------------
    |
    | Once `measurements:reap-unclaimed-orphans` soft-deletes a row (wiping
    | the body-data PII), the row itself stays for an additional window so
    | (a) any FKs from orders that referenced it stay queryable in the
    | audit trail and (b) a panicked support agent can still see "row was
    | reaped on YYYY-MM-DD". After this window, `measurements:purge-soft-
    | deleted` runs forceDelete() on the row.
    |
    | 90 days past the reap point - combined with the 90-day reap window,
    | that's 180 total days from creation in the worst case before a
    | walk-in row is gone for good. Comfortably inside ISO 27001 norms.
    | Override via MEASUREMENT_HARD_DELETE_AFTER_DAYS for staging/dev.
    */
    'hard_delete_after_days' => (int) env('MEASUREMENT_HARD_DELETE_AFTER_DAYS', 90),

    /*
    |--------------------------------------------------------------------------
    | Pre-expiration reminder lead (days)
    |--------------------------------------------------------------------------
    |
    | Number of days BEFORE the reap deadline that
    | `measurements:remind-pending-orphans` fires an SMS to the walk-in's
    | phone: "Your measurements at Nidlo will expire on $date - sign up to
    | claim them." Default 15 means a 90-day retention window triggers
    | reminders at day 75. Setting this to 0 disables the reminder.
    */
    'reminder_lead_days' => (int) env('MEASUREMENT_REMINDER_LEAD_DAYS', 15),

    /*
    |--------------------------------------------------------------------------
    | Auto-invite SMS at park time
    |--------------------------------------------------------------------------
    |
    | When a designer creates a walk-in (pending) measurement, fire an SMS
    | to the parked phone with a claim link. Phone-level dedupe via the
    | `pending_invite_sent_at` column on every pending row for that phone:
    | if any existing pending row already has the column set within
    | `invite_dedupe_hours`, skip the SMS (still set the column on the new
    | row so future logic stays consistent). Disable wholesale via
    | MEASUREMENT_AUTO_INVITE_ENABLED=false (defaults to true in non-
    | testing environments).
    */
    'auto_invite_enabled' => (bool) env('MEASUREMENT_AUTO_INVITE_ENABLED', true),
    'invite_dedupe_hours' => (int) env('MEASUREMENT_INVITE_DEDUPE_HOURS', 24),
];
