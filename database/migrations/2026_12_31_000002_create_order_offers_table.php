<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Every price and deadline offered on an order, so the back-and-forth stays
 * on record. Replaces the single proposal the orders table could hold;
 * proposals still waiting for an answer are carried over.
 */
return new class extends Migration
{
    private const ENDED = ['delivered', 'cancelled', 'declined'];

    public function up(): void
    {
        Schema::create('order_offers', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('order_id')->constrained('orders')->cascadeOnDelete();
            $table->foreignUuid('author_id')->nullable()->constrained('users')->nullOnDelete();
            $table->integer('amount');
            $table->timestamp('deadline')->nullable();
            $table->text('message')->nullable();
            $table->string('state');
            $table->timestamps(6);

            $table->index(['order_id', 'created_at']);
        });

        DB::table('orders')
            ->whereNotNull('counter_price')
            ->select(['id', 'status', 'counter_price', 'counter_message', 'counter_price_by', 'counter_price_at', 'updated_at'])
            ->chunkById(500, function (Collection $orders): void {
                DB::table('order_offers')->insert($orders->map(fn (object $order): array => [
                    'id' => (string) Str::uuid7(),
                    'order_id' => $order->id,
                    'author_id' => $order->counter_price_by,
                    'amount' => $order->counter_price,
                    'message' => $order->counter_message,
                    'state' => in_array($order->status, self::ENDED, true) ? 'closed' : 'open',
                    'created_at' => $order->counter_price_at ?? $order->updated_at,
                    'updated_at' => $order->counter_price_at ?? $order->updated_at,
                ])->all());
            });

        Schema::table('orders', function (Blueprint $table) {
            $table->dropForeign(['counter_price_by']);
            $table->dropColumn(['counter_price', 'counter_message', 'counter_price_by', 'counter_price_at']);
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->integer('counter_price')->nullable();
            $table->text('counter_message')->nullable();
            $table->foreignUuid('counter_price_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('counter_price_at')->nullable();
        });

        DB::table('order_offers')->where('state', 'open')->chunkById(500, function (Collection $offers): void {
            foreach ($offers as $offer) {
                DB::table('orders')->where('id', $offer->order_id)->update([
                    'counter_price' => $offer->amount,
                    'counter_message' => $offer->message,
                    'counter_price_by' => $offer->author_id,
                    'counter_price_at' => $offer->created_at,
                ]);
            }
        });

        Schema::dropIfExists('order_offers');
    }
};
