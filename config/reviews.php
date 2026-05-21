<?php

declare(strict_types=1);

return [

    /*
    |--------------------------------------------------------------------------
    | Auto-hide threshold (BE-NIDLO-REVIEW-07)
    |--------------------------------------------------------------------------
    | A review is auto-hidden once it accrues this many distinct user
    | reports. Hidden reviews stay in the DB but disappear from public
    | designer-profile queries until an admin reviews + restores or
    | confirms the hide.
    */
    'auto_hide_threshold' => env('REVIEW_AUTO_HIDE_THRESHOLD', 3),

    /*
    |--------------------------------------------------------------------------
    | Submission window (QA-BE-REVIEW-001)
    |--------------------------------------------------------------------------
    | Days after order delivery during which the client can still submit
    | a review. Past this window ReviewService::submit rejects with a
    | "review window has closed" validation error. Defaults to 30 days
    | so the legitimate "I'll write it next weekend" path works while
    | a competitor or disgruntled walk-in client can't drop a 1-star
    | drive-by months later.
    */
    'submission_window_days' => (int) env('REVIEW_SUBMISSION_WINDOW_DAYS', 30),

    /*
    |--------------------------------------------------------------------------
    | Review-reminder cadence
    |--------------------------------------------------------------------------
    | The reviews:remind-unreviewed daily command nudges clients whose
    | delivered orders are still unreviewed. Bounded so we never spam:
    |  - delay_hours: wait this long after delivered_at before the FIRST
    |    reminder (the client just got their garment - give them a beat)
    |  - interval_hours: don't re-remind for the same order until this
    |    much time has passed since the previous reminder
    |  - max_attempts: stop after this many total reminders per order;
    |    silence is the implicit "no thanks"
    |
    | The eligibility window itself is the submission_window_days above -
    | a closed window cannot accept a review anyway.
    */
    'reminder_delay_hours' => (int) env('REVIEW_REMINDER_DELAY_HOURS', 24),
    'reminder_interval_hours' => (int) env('REVIEW_REMINDER_INTERVAL_HOURS', 72),
    'reminder_max_attempts' => (int) env('REVIEW_REMINDER_MAX_ATTEMPTS', 3),

];
