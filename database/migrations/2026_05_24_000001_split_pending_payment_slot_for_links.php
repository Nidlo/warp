<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Slice 3b follow-up: link-driven payments collide with the
 * in-app deposit/balance slot.
 *
 * The original `payments_one_pending_per_phase` index enforces:
 *   "one pending Payment per (order_id, type)"
 *
 * That made sense before link payments existed - the in-app flow
 * always picked deposit OR balance and one slot per phase was the
 * right invariant. After Slice 3b, anonymous link payments also
 * write Payment rows with type='balance' (the only type that maps to
 * a freeform amount), so two unrelated link payments on the same
 * order collide with each other AND with any in-app balance attempt.
 *
 * The fix:
 *   1. Scope the existing index to in-app payments only
 *      (`payment_link_id IS NULL`).
 *   2. Add a parallel index for link-driven payments keyed off
 *      `payment_link_id`, so we still get the "one pending per slot"
 *      guarantee at the DB level for those flows.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Drop the original; CREATE INDEX ... IF NOT EXISTS doesn't
        // alter a pre-existing index, so we have to replace it.
        DB::statement('DROP INDEX IF EXISTS payments_one_pending_per_phase');

        DB::statement(<<<'SQL'
            CREATE UNIQUE INDEX payments_one_pending_per_phase
            ON payments (order_id, type)
            WHERE status = 'pending' AND payment_link_id IS NULL
        SQL);

        DB::statement(<<<'SQL'
            CREATE UNIQUE INDEX payments_one_pending_per_link
            ON payments (payment_link_id)
            WHERE status = 'pending' AND payment_link_id IS NOT NULL
        SQL);
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS payments_one_pending_per_link');
        DB::statement('DROP INDEX IF EXISTS payments_one_pending_per_phase');

        DB::statement(<<<'SQL'
            CREATE UNIQUE INDEX payments_one_pending_per_phase
            ON payments (order_id, type)
            WHERE status = 'pending'
        SQL);
    }
};
