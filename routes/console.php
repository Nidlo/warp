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
