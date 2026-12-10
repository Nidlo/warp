<?php

declare(strict_types=1);

use App\Services\Auth\PhoneValidationService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Backfill `orders.client_phone` to the canonical international format.
     *
     * After B64 (signup normalize) + B74 (UpdateOrder normalize) every NEW
     * write goes through `PhoneValidationService::normalize`. This migration
     * walks every existing internal-order row whose `client_phone` is in
     * local format (e.g. `0241234567`) and rewrites it to `+233241234567`,
     * so a future signup with the international form auto-links.
     *
     * Idempotent - rows already in international format pass through
     * `normalize()` unchanged. (BE-NIDLO-COUNTRY-03 / BE-H15)
     */
    public function up(): void
    {
        DB::table('orders')
            ->whereNotNull('client_phone')
            ->whereNull('client_id')
            ->orderBy('id')
            ->chunkById(500, function ($orders) {
                foreach ($orders as $order) {
                    $normalized = PhoneValidationService::normalize($order->client_phone);
                    if ($normalized !== $order->client_phone) {
                        DB::table('orders')
                            ->where('id', $order->id)
                            ->update(['client_phone' => $normalized]);
                    }
                }
            });
    }

    public function down(): void
    {
        // IRREVERSIBLE: this migration rewrites `client_phone` in place
        // to canonical international form and does not store the
        // pre-normalize value, so there's nothing to denormalize back to.
        // Re-running the up() on already-normalized rows is a safe no-op
        // (the helper returns the input unchanged when it's already
        // canonical), so forward-only is the correct contract. (B-LV-11)
    }
};
