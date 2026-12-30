<?php

declare(strict_types=1);

namespace App\GraphQL\Mutations;

use App\Enums\FeatureKey;
use App\Enums\OrderStatus;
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
     * @param  array{orderId: string, userId: string, instructions: string, stepId?: string|null, stage?: string|null}  $args
     * @return array<string, mixed>
     */
    public function assign(mixed $root, array $args): array
    {
        $stage = isset($args['stage']) ? OrderStatus::from($args['stage']) : null;
        $assignment = $this->assignments->assign(
            $args['orderId'],
            $this->viewer(),
            $args['userId'],
            $args['instructions'],
            $args['stepId'] ?? null,
            $stage,
        );

        return $this->present($assignment->load(['assignee.designerProfile', 'assigner.designerProfile', 'order']));
    }

    /**
     * @param  array{id: string, toUserId: string, note: string}  $args
     * @return array<string, mixed>
     */
    public function handOff(mixed $root, array $args): array
    {
        $assignment = $this->assignments->handOff($args['id'], $this->viewer(), $args['toUserId'], $args['note']);

        return $this->present($assignment->load(['assignee.designerProfile', 'assigner.designerProfile', 'order']));
    }

    /**
     * @return list<array{userId: string, name: string}>
     */
    public function handOffTo(Order $order): array
    {
        $viewer = Auth::user();

        return $viewer instanceof User ? $this->assignments->handOffCandidates($order, $viewer) : [];
    }

    /**
     * @param  array{id: string}  $args
     */
    public function release(mixed $root, array $args): bool
    {
        $this->assignments->release($args['id'], $this->viewer());

        return true;
    }

    /**
     * The viewer's open assignments on orders still in progress: in the
     * active atelier, or, outside any atelier, the orders they were
     * invited onto from outside.
     *
     * @return list<array<string, mixed>>
     */
    public function myWork(mixed $root, array $args): array
    {
        $atelier = app()->bound(ActiveContext::class) ? app(ActiveContext::class)->atelier : null;
        $viewer = $this->viewer();
        if ($atelier !== null && ! $this->features->isOn(FeatureKey::TeamProduction, $viewer, $atelier)) {
            return [];
        }

        return OrderAssignment::query()
            ->open()
            ->where('user_id', $viewer->id)
            ->whereHas('order', fn (Builder $q) => $q
                ->when($atelier !== null, fn (Builder $q) => $q->where('organization_id', $atelier?->id))
                ->whereNotIn('status', OrderAssignmentService::CLOSED_STATUSES))
            ->with(['assignee.designerProfile', 'assigner.designerProfile', 'order.designer', 'order.organization'])
            ->latest()
            ->get()
            ->filter(fn (OrderAssignment $assignment): bool => $atelier !== null || $this->isLiveOutsideWork($assignment))
            ->map(fn (OrderAssignment $assignment): array => $this->present($assignment))
            ->values()
            ->all();
    }

    /**
     * Every assignment of an order, oldest first, for its atelier's members
     * or, outside an atelier, its designer. Null for anyone else, so clients
     * and outside collaborators never see the team.
     *
     * @return list<array<string, mixed>>|null
     */
    public function forOrder(Order $order): ?array
    {
        $viewer = Auth::user();
        if (! $viewer instanceof User) {
            return null;
        }
        $atelier = $order->organization_id !== null ? Organization::query()->find($order->organization_id) : null;
        $seesTeam = $atelier !== null ? $atelier->hasMember($viewer) : $order->designer_id === $viewer->id;
        if (! $seesTeam) {
            return null;
        }

        return $order->assignments()
            ->with(['assignee.designerProfile', 'assigner.designerProfile'])
            ->get()
            ->each(fn (OrderAssignment $assignment) => $assignment->setRelation('order', $order))
            ->map(fn (OrderAssignment $assignment): array => $this->present($assignment))
            ->values()
            ->all();
    }

    /** Whether the viewer may put people on this order. */
    public function viewerCanAssign(Order $order): bool
    {
        $viewer = Auth::user();

        return $viewer instanceof User && $this->assignments->canAssign($order, $viewer);
    }

    /**
     * @return array<string, mixed>
     */
    public function present(OrderAssignment $assignment): array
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
            'stepId' => $assignment->step_id,
            'stage' => $assignment->stage?->value,
            'handedFromId' => $assignment->handed_from_id,
            'createdAt' => $assignment->created_at,
            'releasedAt' => $assignment->released_at,
            'external' => $assignee !== null && $assignment->order !== null
                && $this->assignments->isExternal($assignment->order, $assignee),
            'order' => $assignment->order,
        ];
    }

    /** Outside work whose order is not in one of the viewer's ateliers, with team production on for it. */
    private function isLiveOutsideWork(OrderAssignment $assignment): bool
    {
        /** @var Order $order */
        $order = $assignment->order;
        /** @var Organization|null $atelier */
        $atelier = $order->organization;
        /** @var User|null $designer */
        $designer = $order->designer;

        return $this->assignments->isExternal($order, $this->viewer())
            && $this->features->isOn(FeatureKey::TeamProduction, $designer, $atelier);
    }

    private function viewer(): User
    {
        /** @var User $user */
        $user = Auth::user();

        return $user;
    }
}
