<?php

declare(strict_types=1);

namespace App\GraphQL\Mutations;

use App\Models\DesignerProfile;
use App\Models\Measurement;
use App\Models\Order;
use App\Services\Blueprint\BlueprintValidator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

final readonly class CreateOrder
{
    public function __construct(
        private BlueprintValidator $blueprintValidator,
    ) {}

    /**
     * @param  array{input: array{designerId: string, measurementId?: string, blueprint: array, budgetMin: int, budgetMax: int, deadline: string, notes?: string}}  $args
     */
    public function __invoke(mixed $root, array $args): Order
    {
        $input = $args['input'];
        $user = Auth::user();

        // Validate the designer exists and is accepting orders (accept slug or user UUID)
        $designerProfile = DesignerProfile::where('slug', $input['designerId'])->first()
            ?? DesignerProfile::where('user_id', $input['designerId'])->first();

        if (! $designerProfile) {
            throw ValidationException::withMessages([
                'designerId' => ['Designer not found.'],
            ]);
        }

        if (! $designerProfile->is_accepting_orders) {
            throw ValidationException::withMessages([
                'designerId' => ['This designer is not currently accepting orders.'],
            ]);
        }

        // Can't order from yourself
        if ($designerProfile->user_id === $user->id) {
            throw ValidationException::withMessages([
                'designerId' => ['You cannot place an order with yourself.'],
            ]);
        }

        // Validate measurement ownership if provided
        if (! empty($input['measurementId'])) {
            $measurement = Measurement::find($input['measurementId']);

            if (! $measurement || $measurement->user_id !== $user->id) {
                throw ValidationException::withMessages([
                    'measurementId' => ['Invalid measurement profile selected.'],
                ]);
            }
        }

        // Build the full blueprint with budget/deadline for validation
        $blueprint = $input['blueprint'];
        $blueprint['budget_min'] = $input['budgetMin'];
        $blueprint['budget_max'] = $input['budgetMax'];
        $blueprint['deadline'] = $input['deadline'];

        // Validate blueprint against database records
        $this->blueprintValidator->validate($blueprint);

        $deadline = Carbon::parse($input['deadline']);
        $rushThreshold = config('blueprint.validation.rush_threshold_days');
        $isRush = now()->diffInDays($deadline) < $rushThreshold;

        return Order::create([
            'client_id' => $user->id,
            'designer_id' => $designerProfile->user_id,
            'measurement_id' => $input['measurementId'] ?? null,
            'blueprint' => $input['blueprint'],
            'status' => 'pending',
            'budget_min' => $input['budgetMin'],
            'budget_max' => $input['budgetMax'],
            'deadline' => $deadline,
            'is_rush' => $isRush,
            'notes' => $input['notes'] ?? null,
        ]);
    }
}
