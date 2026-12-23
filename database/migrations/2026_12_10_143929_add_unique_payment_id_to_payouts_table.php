<?php

declare(strict_types=1);

use App\Models\Payout;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One payment pays out at most once. The service already checks for an
 * existing payout under a lock; the index makes a second payout impossible
 * even if two workers race past the check.
 */
return new class extends Migration
{
    public function up(): void
    {
        $duplicates = Payout::query()
            ->select('payment_id')
            ->whereNotNull('payment_id')
            ->groupBy('payment_id')
            ->havingRaw('COUNT(*) > 1')
            ->pluck('payment_id');

        if ($duplicates->isNotEmpty()) {
            throw new RuntimeException(
                'Payments with more than one payout must be reconciled before this migration: '
                .$duplicates->implode(', ')
            );
        }

        Schema::table('payouts', function (Blueprint $table): void {
            $table->unique('payment_id');
        });
    }

    public function down(): void
    {
        Schema::table('payouts', function (Blueprint $table): void {
            $table->dropUnique(['payment_id']);
        });
    }
};
