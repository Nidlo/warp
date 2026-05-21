<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Enums\NotificationType;
use App\Models\Order;
use App\Services\Notification\NotificationService;
use App\Services\Review\PendingReviewService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Daily nudge for clients sitting on delivered-but-unreviewed orders.
 * Reviews are the social proof that drives designer discovery, so an
 * empty review tile on a designer who has actually shipped 5 garments
 * is a marketplace loss, not just a UX gap.
 *
 * Bounded by config(reviews.reminder_*): a first reminder fires
 * delay_hours after delivery, then every interval_hours, capped at
 * max_attempts per order. Silence after the cap is the implicit "no
 * thanks" - we never send a 4th. The popup still surfaces the order
 * in-app until they review, so the prompt isn't lost, just quieter.
 *
 * The notifications table itself is the rate-limit ledger; no new
 * column or table is needed. Channel routing (push / email / SMS) is
 * fully delegated to NotificationService - it already honors the
 * user's per-type preferences and quiet hours.
 */
class RemindUnreviewedDeliveries extends Command
{
    protected $signature = 'reviews:remind-unreviewed
        {--dry-run : Report which orders would be reminded without sending.}';

    protected $description = 'Nudge clients with delivered-but-unreviewed orders (in-app + push/email; SMS only for dormant users).';

    public function __construct(
        private readonly PendingReviewService $pendingReviews,
        private readonly NotificationService $notifications,
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        $due = $this->pendingReviews->dueForReminder();

        if ($due->isEmpty()) {
            $this->info('No orders due for a review reminder.');

            return self::SUCCESS;
        }

        $dryRun = (bool) $this->option('dry-run');

        if ($dryRun) {
            $this->info("[dry-run] Would remind {$due->count()} order(s):");
            foreach ($due as $order) {
                $attempt = $this->pendingReviews->reminderCount($order) + 1;
                $this->line("  - order {$order->id} (client {$order->client_id}, attempt #{$attempt})");
            }

            return self::SUCCESS;
        }

        $sent = 0;
        foreach ($due as $order) {
            try {
                $this->sendReminder($order);
                $sent++;
            } catch (\Throwable $e) {
                // Per-order failure must never crash the whole run -
                // the next day's run will retry this order.
                Log::warning('Review-reminder send failed', [
                    'order_id' => $order->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        Log::info('Review reminders sent', ['count' => $sent]);
        $this->info("Reminded {$sent} order(s).");

        return self::SUCCESS;
    }

    private function sendReminder(Order $order): void
    {
        $client = $order->client;
        if ($client === null) {
            return;
        }

        /** @var \App\Models\User|null $designer */
        $designer = $order->designer;
        /** @var \App\Models\DesignerProfile|null $designerProfile */
        $designerProfile = $designer?->designerProfile;
        $designerName = $designerProfile?->display_name
            ?: trim(($designer?->first_name ?? '').' '.($designer?->last_name ?? ''))
            ?: 'your designer';

        $attempt = $this->pendingReviews->reminderCount($order) + 1;

        $title = $attempt === 1
            ? 'How was your order?'
            : 'Still time to share your review';

        $body = "Tell {$designerName} how it went and help other clients pick the right designer.";

        $this->notifications->send(
            $client,
            NotificationType::ReviewReminder,
            $title,
            $body,
            [
                'order_id' => $order->id,
                'designer_id' => $order->designer_id,
                'attempt' => $attempt,
            ],
            actionUrl: "/orders/{$order->id}?review=1",
        );
    }
}
