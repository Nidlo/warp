<?php

declare(strict_types=1);

namespace App\Listeners;

use App\Enums\NotificationType;
use App\Events\ReviewSubmitted;
use App\Models\User;
use App\Services\Notification\NotificationService;

class CreateReviewNotification
{
    public function __construct(
        private readonly NotificationService $notificationService,
    ) {}

    public function handle(ReviewSubmitted $event): void
    {
        $review = $event->review;

        $designer = User::find($review->designer_id);
        if ($designer === null) {
            return;
        }

        $review->loadMissing('reviewer');
        $reviewerName = $review->reviewer?->full_name ?? 'A client';
        $stars = str_repeat('★', $review->rating) . str_repeat('☆', 5 - $review->rating);
        $preview = $review->comment
            ? mb_substr($review->comment, 0, 80)
            : 'No comment';

        $this->notificationService->send(
            user: $designer,
            type: NotificationType::ReviewReceived,
            title: "New {$review->rating}-star review",
            body: "{$reviewerName}: {$stars} — {$preview}",
            data: [
                'review_id' => $review->id,
                'order_id' => $review->order_id,
                'rating' => $review->rating,
            ],
            actionUrl: "/orders/{$review->order_id}",
        );
    }
}
