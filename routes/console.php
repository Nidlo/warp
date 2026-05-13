<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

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
// boundary the GDPR contract relies on — frees up phone/email unique
// slots so post-window re-registrations can create a fresh account.
Schedule::command('users:purge-soft-deleted --days=30')
    ->dailyAt('03:30')
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/users-purge.log'));

// Fitscan continuous-learning data tap. Weekly export of the AI-vs-
// human measurement deltas to JSONL — the calibrator trainer (Phase 5,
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

// Sweeps `measurement_scan_jobs` rows past their expires_at — failed
// jobs keep their images 24h so users can retry; completed jobs flip
// to 5-minute expiry once the FE has picked up the result. Daily at
// 04:15 to avoid colliding with the correction-export sweep above.
Schedule::command('scan-jobs:purge-expired')
    ->dailyAt('04:15')
    ->withoutOverlapping();
