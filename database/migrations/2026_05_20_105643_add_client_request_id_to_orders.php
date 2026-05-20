<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            // Client-supplied idempotency key (UUID). Lets the same designer
            // re-submit the same form (CSRF 419 retry, double-tap, flaky
            // mobile network) without creating duplicate orders. Nullable
            // so legacy / non-form callers are unaffected.
            $table->string('client_request_id', 64)->nullable()->after('is_internal');

            // Unique per designer: two designers can independently mint the
            // same UUID without colliding (vanishingly unlikely but cheap to
            // guarantee). Partial index keeps nulls allowed.
            $table->unique(['designer_id', 'client_request_id'], 'orders_designer_request_id_unique');
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropUnique('orders_designer_request_id_unique');
            $table->dropColumn('client_request_id');
        });
    }
};
