<?php

declare(strict_types=1);

use App\Models\OrderUpdate;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * An order that Nidlo declines because nobody answered has no person behind
 * the change, so its timeline entry carries no user.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('order_updates', function (Blueprint $table) {
            $table->uuid('updated_by')->nullable()->change();
        });
    }

    public function down(): void
    {
        OrderUpdate::query()->whereNull('updated_by')->delete();

        Schema::table('order_updates', function (Blueprint $table) {
            $table->uuid('updated_by')->nullable(false)->change();
        });
    }
};
