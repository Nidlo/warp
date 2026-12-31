<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Enums\NotificationType;
use App\Models\Notification;
use App\Models\Order;
use App\Models\OrderAssignment;
use App\Models\User;
use App\Services\Atelier\OrderAssignmentService;
use App\Services\Notification\NotificationService;
use App\Services\Order\StageTemplateService;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;

/**
 * Tells the people who assign work, and whoever is on the order, when an
 * order in production with open work is past its deadline day. Each person
 * hears once per order: the notifications table is the ledger.
 */
class NotifyLateOrders extends Command
{
    protected $signature = 'orders:notify-late';

    protected $description = 'Tell the team once when an order in production passes its deadline.';

    public function __construct(
        private readonly OrderAssignmentService $assignments,
        private readonly NotificationService $notifications,
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        $sent = 0;

        Order::query()
            ->whereIn('status', array_map(fn ($status) => $status->value, StageTemplateService::PRODUCTION))
            ->where('deadline', '<', now()->subDay())
            ->whereIn('id', OrderAssignment::query()->open()->select('order_id'))
            ->with('assignments.assignee')
            ->chunkById(100, function (Collection $orders) use (&$sent): void {
                foreach ($orders as $order) {
                    try {
                        $sent += $this->notify($order);
                    } catch (\Throwable $e) {
                        Log::warning('Late-order notice failed', [
                            'order_id' => $order->id,
                            'error' => $e->getMessage(),
                        ]);
                    }
                }
            });

        $this->info("Sent {$sent} late-order notice(s).");

        return self::SUCCESS;
    }

    private function notify(Order $order): int
    {
        $people = collect($this->assignments->reviewersOf($order))
            ->merge($order->assignments->whereNull('released_at')->map(fn (OrderAssignment $assignment): ?User => $assignment->assignee)->filter())
            ->unique('id');

        $told = Notification::query()
            ->whereIn('user_id', $people->pluck('id'))
            ->where('type', NotificationType::OrderLate->value)
            ->whereJsonContains('data->order_id', $order->id)
            ->pluck('user_id')
            ->all();

        $garment = $order->blueprint['garment_type'] ?? 'An order';
        $sent = 0;
        foreach ($people as $person) {
            if (in_array($person->id, $told, true)) {
                continue;
            }
            $this->notifications->send(
                $person,
                NotificationType::OrderLate,
                'Order is past its deadline',
                ucfirst((string) $garment).' was due '.Carbon::parse($order->deadline)->toFormattedDateString().' and is still in production.',
                ['order_id' => $order->id, 'organization_id' => $order->organization_id],
                "/orders/{$order->id}",
            );
            $sent++;
        }

        return $sent;
    }
}
