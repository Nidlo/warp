<?php

declare(strict_types=1);

namespace App\GraphQL\Mutations;

use App\Enums\FeatureKey;
use App\GraphQL\Directives\FeatureDirective;
use App\Models\DesignerProfile;
use App\Models\Measurement;
use App\Models\Order;
use App\Models\Organization;
use App\Models\User;
use App\Services\Blueprint\BlueprintValidator;
use App\Services\FeatureSwitches;
use GraphQL\Error\Error;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final readonly class CreateOrder
{
    public function __construct(
        private BlueprintValidator $blueprintValidator,
        private FeatureSwitches $features,
    ) {}

    /**
     * @param  array{input: array{designerId?: string, atelierId?: string, measurementId?: string, blueprint: array, budgetMin: int, budgetMax: int, deadline: string, notes?: string}}  $args
     */
    public function __invoke(mixed $root, array $args): Order
    {
        $input = $args['input'];
        $user = Auth::user();

        $atelier = $this->atelier($input['atelierId'] ?? null, $user);
        $designerProfile = $atelier !== null
            ? DesignerProfile::where('user_id', $atelier->owner_id)->first()
            : $this->designerProfile($input['designerId'] ?? null);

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

        if ($designerProfile->user_id === $user->id || $atelier?->hasMember($user)) {
            throw ValidationException::withMessages([
                'designerId' => [Order::SELF_ORDER_MESSAGE],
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
            'organization_id' => $atelier?->id,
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

    /** Accepts the designer's slug or user id. */
    private function designerProfile(?string $designerId): ?DesignerProfile
    {
        if ($designerId === null) {
            return null;
        }

        return DesignerProfile::where('slug', $designerId)->first()
            ?? DesignerProfile::where('user_id', $designerId)->first();
    }

    /**
     * The atelier the client orders from, when they order from one. The
     * order then belongs to the atelier and its owner is the designer.
     */
    private function atelier(?string $atelierId, User $user): ?Organization
    {
        if ($atelierId === null) {
            return null;
        }

        $atelier = Str::isUuid($atelierId) ? Organization::find($atelierId) : null;
        if ($atelier === null) {
            throw ValidationException::withMessages([
                'atelierId' => ['Atelier not found.'],
            ]);
        }

        if (! $this->features->isOn(FeatureKey::Ateliers, $user, $atelier)) {
            throw new Error(FeatureDirective::UNAVAILABLE);
        }

        return $atelier;
    }
}
