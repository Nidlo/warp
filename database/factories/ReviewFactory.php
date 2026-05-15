<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Order;
use App\Models\Review;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Review>
 */
class ReviewFactory extends Factory
{
    protected $model = Review::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'order_id' => Order::factory(),
            'reviewer_id' => User::factory()->client(),
            'designer_id' => User::factory()->designer(),
            'rating' => fake()->numberBetween(3, 5),
            'comment' => fake()->optional(0.7)->sentence(),
        ];
    }

    public function excellent(): static
    {
        return $this->state(fn () => ['rating' => 5, 'comment' => 'Outstanding work!']);
    }

    public function poor(): static
    {
        return $this->state(fn () => ['rating' => 1, 'comment' => 'Very disappointed.']);
    }

    public function withPhotos(int $count = 2): static
    {
        $photos = array_map(fn (int $i) => [
            'url' => "https://ik.imagekit.io/snad/nidlo/testing/reviews/photo_{$i}.jpg",
            'thumbnail_url' => "https://ik.imagekit.io/snad/nidlo/testing/reviews/photo_{$i}_thumb.jpg",
            'public_id' => 'review_photo_'.fake()->uuid(),
        ], range(1, $count));

        return $this->state(fn () => ['photos' => $photos]);
    }

    public function withDesignerResponse(): static
    {
        return $this->state(fn () => [
            'designer_response' => fake()->sentence(),
            'designer_responded_at' => now(),
        ]);
    }
}
