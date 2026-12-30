<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The stage an assignment covers, as a step on orders with their own stages
 * or a status on Nidlo's, and the assignment it was handed off from.
 * Null stage columns mean the whole order.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('order_assignments', function (Blueprint $table) {
            $table->foreignUuid('step_id')->nullable()->after('instructions')->constrained('order_steps')->nullOnDelete();
            $table->string('stage')->nullable()->after('step_id');
            $table->foreignUuid('handed_from_id')->nullable()->after('stage')->constrained('order_assignments')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('order_assignments', function (Blueprint $table) {
            $table->dropConstrainedForeignId('handed_from_id');
            $table->dropColumn('stage');
            $table->dropConstrainedForeignId('step_id');
        });
    }
};
