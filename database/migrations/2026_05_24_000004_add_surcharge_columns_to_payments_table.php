<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Track the surcharge breakdown on each Payment row so we have a
 * permanent record of what the customer was charged vs what landed in
 * our wallet vs what the designer was owed. `amount` keeps its current
 * meaning (the designer's quoted base, used by PayoutService). The two
 * new columns sit alongside it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->unsignedInteger('nidlo_margin_pesewas')->default(0)->after('amount');
            $table->unsignedInteger('total_charged_pesewas')->nullable()->after('nidlo_margin_pesewas');
        });
    }

    public function down(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->dropColumn(['nidlo_margin_pesewas', 'total_charged_pesewas']);
        });
    }
};
