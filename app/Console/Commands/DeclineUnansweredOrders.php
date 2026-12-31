<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Order;
use App\Services\Order\OrderService;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Log;

/**
 * Declines new orders whose designer never answered in time. Orders placed
 * before the limit was enforced get a notice and a full window first.
 */
class DeclineUnansweredOrders extends Command
{
    protected $signature = 'orders:decline-unanswered';

    protected $description = 'Decline pending orders whose designer missed the response window.';

    public function __construct(
        private readonly OrderService $orders,
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        $started = $this->countChanged(
            Order::query()->awaitingDesigner()->whereNull('respond_by'),
            $this->orders->startResponseWindow(...),
        );
        $declined = $this->countChanged(
            Order::query()->awaitingDesigner()->where('respond_by', '<=', now()),
            $this->orders->declineUnanswered(...),
        );

        $this->info("Declined {$declined} unanswered order(s); gave {$started} older order(s) a full window.");

        return self::SUCCESS;
    }

    /**
     * Run the change on each order, so that one failure doesn't stop the rest.
     *
     * @param  Builder<Order>  $query
     * @param  \Closure(Order): bool  $change
     */
    private function countChanged(Builder $query, \Closure $change): int
    {
        $changed = 0;

        $query->chunkById(100, function (Collection $orders) use ($change, &$changed): void {
            foreach ($orders as $order) {
                try {
                    $changed += $change($order) ? 1 : 0;
                } catch (\Throwable $e) {
                    Log::error('Unanswered order could not be processed', [
                        'order_id' => $order->id,
                        'error' => $e->getMessage(),
                    ]);
                }
            }
        });

        return $changed;
    }
}
