<?php

declare(strict_types=1);

namespace App\Services\Review;

use App\Enums\NotificationType;
use App\Enums\OrderStatus;
use App\Models\Notification;
use App\Models\Order;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * Single source of truth for "is this order pending a review?" Used by
 * both the daily reminder command and the pendingReviews GraphQL query
 * so the popup and the SMS/push nudge never disagree.
 *
 * No new table - eligibility is just (order is delivered, in window,
 * no review row exists) and the rate-limit ledger is the notifications
 * table itself (count rows where type=review_reminder + data.order_id).
 */
final readonly class PendingReviewService
{
    /**
     * Orders the given client still needs to review. Used by the
     * GraphQL pendingReviews query that feeds the in-app popup.
     *
     * @return Collection<int, Order>
     */
    public function forUser(User $user): Collection
    {
        $window = (int) config('reviews.submission_window_days', 30);
        $sinceDelivery = now()->subDays(max($window, 1));

        return Order::query()
            ->where('client_id', $user->id)
            ->where('status', OrderStatus::Delivered->value)
            ->whereNotNull('delivered_at')
            ->where('delivered_at', '>=', $sinceDelivery)
            ->whereDoesntHave(
                'review',
                fn ($q) => $q->where('reviewer_id', $user->id)
            )
            ->with('designer.designerProfile:user_id,display_name,slug')
            ->orderByDesc('delivered_at')
            ->get();
    }

    /**
     * Orders that should receive a review-reminder notification on this
     * run. Applies delay-after-delivery + repeat-interval + cap gates.
     *
     * @return Collection<int, Order>
     */
    public function dueForReminder(): Collection
    {
        $window = (int) config('reviews.submission_window_days', 30);
        $delayHours = (int) config('reviews.reminder_delay_hours', 24);
        $intervalHours = (int) config('reviews.reminder_interval_hours', 72);
        $maxAttempts = (int) config('reviews.reminder_max_attempts', 3);

        $windowStart = now()->subDays(max($window, 1));
        $delayCutoff = now()->subHours(max($delayHours, 1));
        $intervalCutoff = now()->subHours(max($intervalHours, 1));

        // First pass: delivered, in window, past the post-delivery grace,
        // and not yet reviewed. We do the per-order ledger walk below
        // because counting against the notifications table per row is
        // cheaper than a correlated subquery here and the eligible set
        // is small in practice (only orders without a review).
        $candidates = Order::query()
            ->where('status', OrderStatus::Delivered->value)
            ->whereNotNull('delivered_at')
            ->where('delivered_at', '>=', $windowStart)
            ->where('delivered_at', '<=', $delayCutoff)
            ->whereDoesntHave('review')
            ->with('client')
            ->get();

        return $candidates->filter(function (Order $order) use ($intervalCutoff, $maxAttempts): bool {
            if ($order->client === null) {
                return false;
            }

            $sent = $this->reminderCount($order);
            if ($sent >= $maxAttempts) {
                return false;
            }

            // First reminder: only the delay gate matters (already applied).
            // Subsequent reminders: respect the interval gate.
            if ($sent === 0) {
                return true;
            }

            $lastSentAt = $this->lastReminderAt($order);

            return $lastSentAt === null || $lastSentAt->lessThanOrEqualTo($intervalCutoff);
        })->values();
    }

    public function reminderCount(Order $order): int
    {
        return Notification::query()
            ->where('user_id', $order->client_id)
            ->where('type', NotificationType::ReviewReminder->value)
            ->whereJsonContains('data->order_id', $order->id)
            ->count();
    }

    public function lastReminderAt(Order $order): ?\Illuminate\Support\Carbon
    {
        $latest = Notification::query()
            ->where('user_id', $order->client_id)
            ->where('type', NotificationType::ReviewReminder->value)
            ->whereJsonContains('data->order_id', $order->id)
            ->latest('created_at')
            ->value('created_at');

        return $latest instanceof \Illuminate\Support\Carbon ? $latest : null;
    }
}
