<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Track when a designer advanced an order from `confirmed` → `fabric_ready`
     * without a recorded deposit payment. The platform stops blocking that
     * transition (designers extend credit, walk-in clients pay offline,
     * etc.) but still records the override so admins can audit it later.
     * Default false so existing rows aren't surprised by the flag.
     */
    public function up(): void
    {
        Schema::table('order_updates', function (Blueprint $table) {
            $table->boolean('proceeded_without_deposit')
                ->default(false)
                ->after('photos');
        });
    }

    public function down(): void
    {
        Schema::table('order_updates', function (Blueprint $table) {
            $table->dropColumn('proceeded_without_deposit');
        });
    }
};
