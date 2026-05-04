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

];
