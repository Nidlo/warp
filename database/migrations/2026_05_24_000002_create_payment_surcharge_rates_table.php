<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Country-level surcharge config. Customer pays link.amount + Nidlo
 * margin (capped). The gateway's deposit fee is layered on top by the
 * gateway itself and never lands in our books, so we don't model it
 * here. The margin funds:
 *   - the gateway's withdrawal fee debited from our wallet on payout
 *   - a small platform spread (~1% at the 2%/0% default)
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payment_surcharge_rates', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('country_code', 2)->unique();
            $table->unsignedSmallInteger('nidlo_margin_bps');
            $table->unsignedInteger('nidlo_margin_cap_pesewas');
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->index('is_active');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_surcharge_rates');
    }
};
