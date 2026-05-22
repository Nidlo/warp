<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Slice 3b: support anonymous pay-by-link.
 *
 * `payer_id` becomes nullable so a client paying via a shared link
 * (no app account, no User row) can still produce a Payment row.
 * `payment_link_id` ties the Payment back to the link that triggered
 * it so the webhook handler can mark the link `used`.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            // SQLite (driver used for some unit tests) doesn't support
            // dropForeign without doctrine/dbal in older Laravel, but
            // Laravel 12 + Postgres handles it cleanly. We replay the
            // FK so the relationship survives the alteration.
            $table->foreignUuid('payer_id')->nullable()->change();

            $table->foreignUuid('payment_link_id')
                ->nullable()
                ->after('payer_id')
                ->constrained('payment_links')
                ->nullOnDelete();

            $table->index('payment_link_id');
        });
    }

    public function down(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->dropForeign(['payment_link_id']);
            $table->dropColumn('payment_link_id');
            $table->foreignUuid('payer_id')->nullable(false)->change();
        });
    }
};
