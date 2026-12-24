<?php

declare(strict_types=1);

namespace App\Services\Review;

use App\Enums\OrderStatus;
use App\Events\ReviewSubmitted;
use App\Models\DesignerProfile;
use App\Models\Order;
use App\Models\Review;
use App\Models\User;
use App\Services\Media\ImageKitService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

class ReviewService
{
    private const MAX_COMMENT_LENGTH = 1000;

    private const MAX_RESPONSE_LENGTH = 500;

    private const MAX_PHOTOS = 3;

    public function __construct(
        private readonly ImageKitService $imageKit,
    ) {}

    /**
     * Submit a review for a delivered order.
     *
     * @param  UploadedFile[]|null  $photoFiles
     *
     * @throws ValidationException
     */
    public function submitReview(
        Order $order,
        User $reviewer,
        int $rating,
        ?string $comment = null,
        ?array $photoFiles = null,
    ): Review {
        $this->assertCanReview($order, $reviewer);
        $this->validateRating($rating);
        $this->validateComment($comment);

        $photos = null;
        if ($photoFiles !== null && count($photoFiles) > 0) {
            $this->validatePhotoCount($photoFiles);
            $photos = array_map(
                fn (UploadedFile $file) => $this->imageKit->upload($file, 'reviews'),
                $photoFiles,
            );
        }

        $review = DB::transaction(function () use ($order, $reviewer, $rating, $comment, $photos): Review {
            $review = Review::create([
                'order_id' => $order->id,
                'reviewer_id' => $reviewer->id,
                'designer_id' => $order->designer_id,
                'rating' => $rating,
                'comment' => $comment,
                'photos' => $photos,
            ]);

            $this->recalculateDesignerRating($order->designer_id);

            return $review;
        });

        try {
            event(new ReviewSubmitted($review));
        } catch (\Throwable $e) {
            Log::warning('Failed to broadcast ReviewSubmitted event', [
                'review_id' => $review->id,
                'error' => $e->getMessage(),
            ]);
        }

        return $review;
    }

    /**
     * Designer responds to a review (one response, immutable).
     *
     * @throws ValidationException
     */
    public function respondToReview(
        Review $review,
        User $designer,
        string $response,
    ): Review {
        if ($review->designer_id !== $designer->id) {
            throw ValidationException::withMessages([
                'authorization' => ['Only the reviewed designer can respond.'],
            ]);
        }

        if ($review->hasDesignerResponse()) {
            throw ValidationException::withMessages([
                'response' => ['A response has already been submitted for this review.'],
            ]);
        }

        $this->validateResponse($response);

        $review->update([
            'designer_response' => $response,
            'designer_responded_at' => now(),
        ]);

        return $review->refresh();
    }

    /**
     * Recalculate designer's rating_avg and total_reviews on DesignerProfile.
     */
    public function recalculateDesignerRating(string $designerId): void
    {
        $stats = Review::where('designer_id', $designerId)
            ->personal()
            ->selectRaw('COUNT(*) as total, COALESCE(AVG(rating), 0) as average')
            ->first();

        DesignerProfile::where('user_id', $designerId)->update([
            'rating_avg' => round((float) $stats->average, 2),
            'total_reviews' => (int) $stats->total,
        ]);
    }

    /**
     * Get rating breakdown for a designer (count per star level).
     *
     * @return array<int, int> e.g. [5 => 12, 4 => 8, 3 => 3, 2 => 1, 1 => 0]
     */
    public function getRatingBreakdown(string $designerId): array
    {
        $counts = Review::where('designer_id', $designerId)
            ->personal()
            ->selectRaw('rating, COUNT(*) as count')
            ->groupBy('rating')
            ->pluck('count', 'rating')
            ->toArray();

        $breakdown = [];
        for ($i = 5; $i >= 1; $i--) {
            $breakdown[$i] = $counts[$i] ?? 0;
        }

        return $breakdown;
    }

    // ── Validation Helpers ──────────────────────────────────

    /**
     * @throws ValidationException
     */
    private function assertCanReview(Order $order, User $reviewer): void
    {
        if ($order->client_id !== $reviewer->id) {
            throw ValidationException::withMessages([
                'authorization' => ['Only the client who placed this order can submit a review.'],
            ]);
        }

        if ($order->status !== OrderStatus::Delivered) {
            throw ValidationException::withMessages([
                'order' => ['Reviews can only be submitted for delivered orders.'],
            ]);
        }

        // QA-BE-REVIEW-001 - submission window. Anchor on the most recent
        // OrderUpdate row that flipped status to Delivered, NOT on
        // orders.updated_at (which moves for unrelated reasons such as
        // admin status overrides or blueprint patches). When that row
        // can't be found (legacy data pre-OrderUpdate-tracking) the
        // window check is skipped to avoid bricking review submission
        // for migrated rows.
        $window = (int) config('reviews.submission_window_days', 30);
        $deliveredAt = $order->updates()
            ->where('to_status', OrderStatus::Delivered->value)
            ->latest('id')
            ->value('created_at');
        if ($window > 0 && $deliveredAt !== null) {
            $cutoff = $deliveredAt->copy()->addDays($window);
            if (now()->greaterThan($cutoff)) {
                throw ValidationException::withMessages([
                    'order' => ["The {$window}-day review window for this order has closed."],
                ]);
            }
        }

        $existingReview = Review::where('order_id', $order->id)
            ->where('reviewer_id', $reviewer->id)
            ->exists();

        if ($existingReview) {
            throw ValidationException::withMessages([
                'review' => ['You have already submitted a review for this order.'],
            ]);
        }
    }

    /**
     * @throws ValidationException
     */
    private function validateRating(int $rating): void
    {
        if ($rating < 1 || $rating > 5) {
            throw ValidationException::withMessages([
                'rating' => ['Rating must be between 1 and 5.'],
            ]);
        }
    }

    /**
     * @throws ValidationException
     */
    private function validateComment(?string $comment): void
    {
        if ($comment !== null && mb_strlen($comment) > self::MAX_COMMENT_LENGTH) {
            throw ValidationException::withMessages([
                'comment' => ['Comment must not exceed '.self::MAX_COMMENT_LENGTH.' characters.'],
            ]);
        }
    }

    /**
     * @throws ValidationException
     */
    private function validateResponse(string $response): void
    {
        if (mb_strlen(trim($response)) === 0) {
            throw ValidationException::withMessages([
                'response' => ['Response cannot be empty.'],
            ]);
        }

        if (mb_strlen($response) > self::MAX_RESPONSE_LENGTH) {
            throw ValidationException::withMessages([
                'response' => ['Response must not exceed '.self::MAX_RESPONSE_LENGTH.' characters.'],
            ]);
        }
    }

    /**
     * @param  UploadedFile[]  $photoFiles
     *
     * @throws ValidationException
     */
    private function validatePhotoCount(array $photoFiles): void
    {
        if (count($photoFiles) > self::MAX_PHOTOS) {
            throw ValidationException::withMessages([
                'photos' => ['Maximum '.self::MAX_PHOTOS.' photos allowed.'],
            ]);
        }
    }
}
