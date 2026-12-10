<?php

declare(strict_types=1);

namespace App\GraphQL\Mutations;

use App\Models\Review;
use App\Models\ReviewReport;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final readonly class ReportReview
{
    /**
     * @param  array{reviewId: string, reason: string}  $args
     */
    public function __invoke(mixed $root, array $args): bool
    {
        /** @var User $user */
        $user = Auth::user();

        $review = Review::find($args['reviewId']);
        if ($review === null) {
            throw ValidationException::withMessages([
                'reviewId' => ['Review not found.'],
            ]);
        }

        if ($review->reviewer_id === $user->id) {
            throw ValidationException::withMessages([
                'reviewId' => ['You cannot report your own review.'],
            ]);
        }

        $reason = trim($args['reason']);
        if ($reason === '' || mb_strlen($reason) > 200) {
            throw ValidationException::withMessages([
                'reason' => ['Reason must be 1-200 characters.'],
            ]);
        }

        // Wrap in a transaction so the count + auto-hide stay consistent
        // even if two reports race each other.
        DB::transaction(function () use ($review, $user, $reason): void {
            $report = ReviewReport::firstOrCreate(
                [
                    'review_id' => $review->id,
                    'reporter_id' => $user->id,
                ],
                ['reason' => $reason],
            );

            // First-time-by-this-user - count it. Subsequent reports by the
            // same user are no-ops (the unique constraint also defends).
            if ($report->wasRecentlyCreated) {
                $review->refresh();
                $review->report_count = $review->report_count + 1;

                $threshold = (int) config('reviews.auto_hide_threshold', 3);
                if (
                    $review->hidden_at === null
                    && $review->report_count >= $threshold
                ) {
                    $review->hidden_at = now();
                    $review->hide_reason = 'auto_threshold';
                }

                $review->save();
            }
        });

        return true;
    }
}
