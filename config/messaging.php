<?php

declare(strict_types=1);

return [
    /*
     * Days of outbound-message logs (SMS + email) to keep before the daily
     * `messaging:prune` command hard-deletes them. Admin can override this
     * at runtime via the `messaging.retention_days` system setting; this is
     * the fallback default. Minimum enforced at 1 day in code.
     */
    'retention_days' => (int) env('MESSAGING_RETENTION_DAYS', 30),
];
