<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\BlueprintDraftStatus;
use App\Enums\DraftParty;
use App\Models\BlueprintDraft;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<BlueprintDraft>
 */
class BlueprintDraftFactory extends Factory
{
    protected $model = BlueprintDraft::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        // Client-originated by default: client is the initiator, ball is in
        // the designer's court (shared).
        $client = User::factory()->client();
        $designer = User::factory()->designer();

        return [
            'initiator_id' => $client,
            'initiator_role' => DraftParty::Client,
            'client_id' => $client,
            'designer_id' => $designer,
            'blueprint' => [
                'garment_type' => 'dress',
                'occasion' => 'wedding',
                'design_details' => [
                    'neckline' => 'v_neck',
                    'sleeve_style' => 'long',
                    'length' => 'floor',
                    'fit' => 'fitted',
                ],
                'fabric_type' => 'lace',
            ],
            'budget_min' => fake()->numberBetween(10000, 30000),
            'budget_max' => fake()->numberBetween(30000, 100000),
            'proposed_deadline' => now()->addDays(21)->toDateString(),
            'status' => BlueprintDraftStatus::Shared,
            'current_turn' => DraftParty::Designer,
        ];
    }

    public function designerOriginated(): static
    {
        return $this->state(function (array $attributes) {
            return [
                'initiator_id' => $attributes['designer_id'],
                'initiator_role' => DraftParty::Designer,
                'current_turn' => DraftParty::Client,
            ];
        });
    }

    public function accepted(): static
    {
        return $this->state(fn () => ['status' => BlueprintDraftStatus::Accepted]);
    }
}
