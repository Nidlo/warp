<?php

declare(strict_types=1);

use App\Enums\OrderStatus;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Add a CHECK constraint pinning `orders.status` to the OrderStatus enum
     * cases. The column was originally declared `string(30)` so a typo or
     * out-of-band UPDATE could land bad data and break the enum cast at read
     * time. (BE-NIDLO-ORDER-14 / BE-M12)
     */
    public function up(): void
    {
        $allowed = collect(OrderStatus::cases())
            ->map(fn ($c) => "'".$c->value."'")
            ->implode(', ');

        DB::statement("ALTER TABLE orders ADD CONSTRAINT orders_status_check CHECK (status IN ({$allowed}))");
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE orders DROP CONSTRAINT IF EXISTS orders_status_check');
    }
};
