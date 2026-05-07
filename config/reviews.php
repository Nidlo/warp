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

];
