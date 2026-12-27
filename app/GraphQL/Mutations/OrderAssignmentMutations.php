<?php

declare(strict_types=1);

namespace App\GraphQL\Mutations;

use App\Enums\FeatureKey;
use App\Models\Order;
use App\Models\OrderAssignment;
use App\Models\Organization;
use App\Models\User;
use App\Services\Atelier\OrderAssignmentService;
use App\Services\Context\ActiveContext;
use App\Services\FeatureSwitches;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;

final readonly class OrderAssignmentMutations
{
    public function __construct(
        private OrderAssignmentService $assignments,
        private FeatureSwitches $features,
    ) {}

    /**
     * @param  array{orderId: string, userId: string, instructions: string}  $args
     * @return array<string, mixed>
     */
    public function assign(mixed $root, array $args): array
    {
        $assignment = $this->assignments->assign($args['orderId'], $this->viewer(), $args['userId'], $args['instructions']);

        return self::present($assignment->load(['assignee.designerProfile', 'assigner.designerProfile', 'order']));
    }

    /**
     * @param  array{orderId: string}  $args
     */
    public function release(mixed $root, array $args): bool
    {
        $this->assignments->release($args['orderId'], $this->viewer());

        return true;
    }

    /**
     * The viewer's open assignments in the active atelier, on orders still in progress.
     *
     * @return list<array<string, mixed>>
     */
    public function myWork(mixed $root, array $args): array
    {
        $atelier = app()->bound(ActiveContext::class) ? app(ActiveContext::class)->atelier : null;
        $viewer = $this->viewer();
        if ($atelier === null || ! $this->features->isOn(FeatureKey::TeamProduction, $viewer, $atelier)) {
            return [];
        }

        return OrderAssignment::query()
            ->open()
            ->where('user_id', $viewer->id)
            ->whereHas('order', fn (Builder $q) => $q
                ->where('organization_id', $atelier->id)
                ->whereNotIn('status', OrderAssignmentService::CLOSED_STATUSES))
            ->with(['assignee.designerProfile', 'assigner.designerProfile', 'order'])
            ->latest()
            ->get()
            ->map(fn (OrderAssignment $assignment): array => self::present($assignment))
            ->values()
            ->all();
    }

    /**
     * Every assignment of an atelier order, oldest first. Null for anyone
     * outside the atelier, so clients never see the team.
     *
     * @return list<array<string, mixed>>|null
     */
    public function forOrder(Order $order): ?array
    {
        $viewer = Auth::user();
        $atelier = $order->organization_id !== null ? Organization::query()->find($order->organization_id) : null;
        if (! $viewer instanceof User || $atelier === null || ! $atelier->hasMember($viewer)) {
            return null;
        }

        return $order->assignments()
            ->with(['assignee.designerProfile', 'assigner.designerProfile'])
            ->get()
            ->each(fn (OrderAssignment $assignment) => $assignment->setRelation('order', $order))
            ->map(fn (OrderAssignment $assignment): array => self::present($assignment))
            ->values()
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    private static function present(OrderAssignment $assignment): array
    {
        /** @var User|null $assignee */
        $assignee = $assignment->assignee;
        /** @var User|null $assigner */
        $assigner = $assignment->assigner;

        return [
            'id' => $assignment->id,
            'assigneeId' => $assignment->user_id,
            'assigneeName' => $assignee !== null ? OrderAssignmentService::nameOf($assignee) : 'Member',
            'assignedByName' => $assigner !== null ? OrderAssignmentService::nameOf($assigner) : null,
            'instructions' => $assignment->instructions,
            'createdAt' => $assignment->created_at,
            'releasedAt' => $assignment->released_at,
            'order' => $assignment->order,
        ];
    }

    private function viewer(): User
    {
        /** @var User $user */
        $user = Auth::user();

        return $user;
    }
}
