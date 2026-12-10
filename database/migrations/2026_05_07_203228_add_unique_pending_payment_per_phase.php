<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * BE-H4 - closes the race in `expireStalePendingPayments`.
 *
 * The audit window:
 *   1. User A taps "Pay deposit" (initiate flow runs).
 *   2. Webhook for an OLD pending payment on the same (order, type)
 *      arrives mid-flight, marks the old row as success.
 *   3. The current initiate's `expireStalePendingPayments` SELECT-then-
 *      UPDATE finds nothing stale.
 *   4. validate, then create a NEW pending payment.
 *   5. Result: one success + one pending for the same phase, both
 *      potentially marked success → double-charge risk.
 *
 * Same shape with two parallel initiate calls in the same instant.
 *
 * Application-layer locking would help, but a partial unique index
 * makes the invariant impossible to violate at the DB layer. Postgres
 * supports `WHERE status = 'pending'` so successful + failed +
 * refunded rows are unaffected (they can co-exist for the same
 * (order, type)).
 *
 * If the migration fails on `up()`, that's a real data state worth
 * looking at: there are already duplicate pending payments for some
 * (order, type). Resolve by walking duplicates and marking the older
 * ones as `failed` with `provider_status = 'expired'` before re-running.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            CREATE UNIQUE INDEX IF NOT EXISTS payments_one_pending_per_phase
            ON payments (order_id, type)
            WHERE status = 'pending'
        SQL);
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS payments_one_pending_per_phase');
    }
};
