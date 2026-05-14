<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::rename('order_materials', 'order_items');

        Schema::table('order_items', function (Blueprint $table) {
            $table->string('item_type', 50)->nullable()->after('order_id');
            $table->text('description')->nullable()->after('name');
            $table->jsonb('metadata')->nullable()->after('description');
            $table->index('item_type');
        });

        // Every row that existed before this migration was a "material" by
        // definition (the old table didn't have any other concept). Backfill
        // explicitly so downstream consumers can rely on item_type being set.
        DB::table('order_items')->whereNull('item_type')->update(['item_type' => 'material']);
    }

    public function down(): void
    {
        Schema::table('order_items', function (Blueprint $table) {
            $table->dropIndex(['item_type']);
            $table->dropColumn(['item_type', 'description', 'metadata']);
        });

        Schema::rename('order_items', 'order_materials');
    }
};
