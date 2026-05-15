<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\DesignerProfile;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends \Illuminate\Database\Eloquent\Factories\Factory<\App\Models\DesignerProfile>
 */
class DesignerProfileFactory extends Factory
{
    protected $model = DesignerProfile::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory()->designer(),
            'bio' => fake()->paragraph(),
            'specializations' => fake()->randomElements(
                ['kaba-and-slit', 'wedding-dress', 'suit-tuxedo', 'ankara-styles', 'casual-wear', 'traditional-kente'],
                fake()->numberBetween(1, 3),
            ),
            'pricing_min' => fake()->numberBetween(5000, 20000),
            'pricing_max' => fake()->numberBetween(20000, 100000),
            'is_accepting_orders' => true,
            'profile_completeness' => 0,
        ];
    }

    public function complete(): static
    {
        return $this->state(fn (array $attributes) => [
            'bio' => fake()->paragraphs(2, true),
            'specializations' => ['kaba-and-slit', 'wedding-dress', 'suit-tuxedo'],
            'pricing_min' => 10000,
            'pricing_max' => 50000,
            'portfolio_images' => [
                ['url' => 'https://ik.imagekit.io/snad/nidlo/testing/portfolio/1.jpg', 'thumbnail_url' => 'https://ik.imagekit.io/snad/nidlo/testing/portfolio/1_thumb.jpg', 'caption' => 'Design 1', 'order' => 0],
                ['url' => 'https://ik.imagekit.io/snad/nidlo/testing/portfolio/2.jpg', 'thumbnail_url' => 'https://ik.imagekit.io/snad/nidlo/testing/portfolio/2_thumb.jpg', 'caption' => 'Design 2', 'order' => 1],
                ['url' => 'https://ik.imagekit.io/snad/nidlo/testing/portfolio/3.jpg', 'thumbnail_url' => 'https://ik.imagekit.io/snad/nidlo/testing/portfolio/3_thumb.jpg', 'caption' => 'Design 3', 'order' => 2],
            ],
            'is_accepting_orders' => true,
            'profile_completeness' => 80,
        ]);
    }

    public function searchable(): static
    {
        return $this->complete()->state(fn (array $attributes) => [
            'profile_completeness' => 70,
        ]);
    }

    public function notSearchable(): static
    {
        return $this->state(fn (array $attributes) => [
            'profile_completeness' => 30,
        ]);
    }

    public function withRating(float $rating = 4.5, int $reviews = 10): static
    {
        return $this->state(fn (array $attributes) => [
            'rating_avg' => $rating,
            'total_reviews' => $reviews,
        ]);
    }
}
