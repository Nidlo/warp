<?php

declare(strict_types=1);

use App\Enums\OrderStatus;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Rebuild orders_status_check to include OrderStatus::Paused. The
     * original constraint (2026_05_03_155028) was generated from
     * OrderStatus::cases() at the time it ran, so dev / staging / prod
     * databases that migrated BEFORE Paused was added still have the
     * pre-Paused allowed list. The pauseOrder mutation then fails with
     * SQLSTATE 23514 "violates check constraint orders_status_check".
     *
     * Drop and re-add from current OrderStatus cases. The new
     * constraint is identical in name + shape, just with the
     * additional 'paused' value.
     */
    public function up(): void
    {
        $allowed = collect(OrderStatus::cases())
            ->map(fn ($c) => "'".$c->value."'")
            ->implode(', ');

        DB::statement('ALTER TABLE orders DROP CONSTRAINT IF EXISTS orders_status_check');
        DB::statement("ALTER TABLE orders ADD CONSTRAINT orders_status_check CHECK (status IN ({$allowed}))");
    }

    public function down(): void
    {
        // Restore the pre-Paused allowed list. Hard-coded so reversal
        // works even after Paused was added to the enum (otherwise
        // collect(OrderStatus::cases()) would still include it).
        $previous = ['pending', 'confirmed', 'fabric_ready', 'cutting', 'sewing', 'finishing', 'ready', 'delivered', 'cancelled', 'declined'];
        $allowed = collect($previous)->map(fn ($v) => "'{$v}'")->implode(', ');

        DB::statement('ALTER TABLE orders DROP CONSTRAINT IF EXISTS orders_status_check');
        DB::statement("ALTER TABLE orders ADD CONSTRAINT orders_status_check CHECK (status IN ({$allowed}))");
    }
};
