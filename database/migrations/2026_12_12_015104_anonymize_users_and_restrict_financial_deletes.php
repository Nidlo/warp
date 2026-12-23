<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Accounts are anonymised, never hard-deleted, so the other party's orders
 * and every money record survive a right-to-be-forgotten request. The
 * financial and audit tables therefore refuse a user delete instead of
 * cascading it away.
 */
return new class extends Migration
{
    /** @var array<int, array{0: string, 1: string}> */
    private array $restricted = [
        ['payments', 'payer_id'],
        ['payouts', 'designer_id'],
        ['reviews', 'reviewer_id'],
        ['reviews', 'designer_id'],
        ['audit_logs', 'actor_id'],
        ['external_payments', 'recorded_by'],
    ];

    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->timestamp('anonymized_at')->nullable();
        });

        foreach ($this->restricted as [$tableName, $column]) {
            Schema::table($tableName, function (Blueprint $table) use ($column) {
                $table->dropForeign([$column]);
                $table->foreign($column)->references('id')->on('users')->restrictOnDelete();
            });
        }
    }

    public function down(): void
    {
        foreach ($this->restricted as [$tableName, $column]) {
            Schema::table($tableName, function (Blueprint $table) use ($column) {
                $table->dropForeign([$column]);
                $table->foreign($column)->references('id')->on('users')->cascadeOnDelete();
            });
        }

        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('anonymized_at');
        });
    }
};
