<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Ping Healthchecks.io every minute to confirm the scheduler is ticking.
// HEALTHCHECKS_SCHEDULER_URL is env-specific; omit it in local/testing to
// skip the ping without any code change.
Schedule::call(function () {
    $url = config('services.healthchecks.scheduler_url');
    if ($url) {
        rescue(fn () => Http::timeout(5)->get($url));
    }
})->everyMinute()->name('healthchecks-ping')->withoutOverlapping();

// Refund unclaimed payouts (designer never added wallet account) every 4 hours
Schedule::command('payouts:refund-unclaimed --hours=24')
    ->everyFourHours()
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/refund-unclaimed.log'));

// Prune expired Sanctum personal-access tokens daily so leaked back-compat
// bearer tokens cannot live forever (config/sanctum.php expiration is 60min).
Schedule::command('sanctum:prune-expired --hours=24')
    ->daily()
    ->withoutOverlapping();

// Hard-delete users past the 30-day RTBF recovery window. This is the
// boundary the GDPR contract relies on - frees up phone/email unique
// slots so post-window re-registrations can create a fresh account.
Schedule::command('users:purge-soft-deleted --days=30')
    ->dailyAt('03:30')
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/users-purge.log'));

// Alert finance to payouts and refunds whose transfer outcome is still
// unknown, so a missed gateway callback never leaves money in limbo.
Schedule::command('payments:report-unsettled --hours=2')
    ->hourly()
    ->withoutOverlapping();

// End timed suspensions (the automatic 24 h one after three warnings)
// once deactivated_until passes, so the account record matches reality.
Schedule::command('users:lift-expired-suspensions')
    ->hourly()
    ->withoutOverlapping();

// Fitscan continuous-learning data tap. Weekly export of the AI-vs-
// human measurement deltas to JSONL - the calibrator trainer (Phase 5,
// not built yet) consumes these files. Runs Sunday 03:45 UTC, AFTER
// the daily 03:30 user-purge so any users hard-deleted during the
// previous day are already gone from the source view.
Schedule::command('fitscan:export-corrections')
    ->weeklyOn(0, '03:45')
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/fitscan-export.log'));

// Retention sweep on the cached JSONL files. Bounds the worst-case
// "deleted user's rows still sit in an old export" window at 90 days.
// The live correction_examples view already filters soft-deleted
// rows; this command closes the gap on previously-cached files.
// Runs daily at 04:00 UTC.
Schedule::command('fitscan:purge-correction-exports --days=90')
    ->dailyAt('04:00')
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/fitscan-export.log'));

// Sweeps `measurement_scan_jobs` rows past their expires_at - failed
// jobs keep their images 24h so users can retry; completed jobs flip
// to 5-minute expiry once the FE has picked up the result. Daily at
// 04:15 to avoid colliding with the correction-export sweep above.
Schedule::command('scan-jobs:purge-expired')
    ->dailyAt('04:15')
    ->withoutOverlapping();

// Retention reaper for walk-in measurements that never got claimed.
// Soft-deletes orphans (user_id IS NULL + non-null pending_client_phone)
// past config('measurements.orphan_retention_days') - default 90.
// Routes through MeasurementService::delete for the PII-wipe path.
// Daily at 04:30 - staggered after the scan-jobs sweep.
Schedule::command('measurements:reap-unclaimed-orphans')
    ->dailyAt('04:30')
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/reap-orphans.log'));

// Day-75 (or whatever `reminder_lead_days` resolves to) reminder SMS to
// walk-in phones whose parked measurements are about to expire. Idempotent
// per phone via `pending_reminder_sent_at`. Daily at 04:35.
Schedule::command('measurements:remind-pending-orphans')
    ->dailyAt('04:35')
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/measurements-reminders.log'));

// Second-stage hard-delete purger for measurement rows past the reap
// window. Frees storage + removes the tombstone row entirely once it has
// sat soft-deleted for `hard_delete_after_days` (default 90 = ~180 total
// from creation). Daily at 04:45 - runs AFTER the reaper so a same-day
// reap doesn't immediately become a purge candidate.
Schedule::command('measurements:purge-soft-deleted')
    ->dailyAt('04:45')
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/measurements-purge.log'));

// Prune outbound-message logs (SMS + email) past the retention window.
// Default 30 days, admin-overridable via the messaging.retention_days
// system setting. Daily at 04:50, after the other overnight retention sweeps.
Schedule::command('messaging:prune')
    ->dailyAt('04:50')
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/messaging-prune.log'));

// Zero the rolling `profile_views_this_week` counter every Monday 00:00.
// Paired with the end-of-week TTL on the dedup key in TrackProfileView so
// the column and the rate-limit window flip back to zero together.
Schedule::command('profile-views:reset-weekly')
    ->weeklyOn(1, '00:00')
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/profile-views-reset.log'));

// Refresh the internal designer performance-review flags from live order
// data so the ops audit queue stays current. Daily at 05:00, after the
// overnight retention sweeps and before business hours. Internal only; never
// surfaced to clients.
Schedule::command('designers:recompute-performance-flags')
    ->dailyAt('05:00')
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/designer-performance-flags.log'));

// Daily nudge for clients sitting on delivered-but-unreviewed orders.
// Bounded by config(reviews.reminder_*): first send 24h after delivery,
// then every 72h, capped at 3 per order. 09:00 local so the notification
// lands during waking hours, not in a 4am quiet-hours buffer.
Schedule::command('reviews:remind-unreviewed')
    ->dailyAt('09:00')
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/review-reminders.log'));

// Daily, once per person per order: the team hears when an order with open
// production work passes its deadline.
Schedule::command('orders:notify-late')
    ->dailyAt('08:00')
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/late-orders.log'));

// Decline new orders whose designer never answered within the response
// window, and refund and tell the client.
Schedule::command('orders:decline-unanswered')
    ->everyFiveMinutes()
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/unanswered-orders.log'));
