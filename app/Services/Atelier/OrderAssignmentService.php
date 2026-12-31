<?php

declare(strict_types=1);

namespace App\Services\Atelier;

use App\Enums\AtelierPermission;
use App\Enums\FeatureKey;
use App\Enums\NotificationType;
use App\Enums\OrderStatus;
use App\GraphQL\Directives\FeatureDirective;
use App\Models\DesignerProfile;
use App\Models\Order;
use App\Models\OrderAssignment;
use App\Models\OrderStep;
use App\Models\Organization;
use App\Models\OrganizationMember;
use App\Models\User;
use App\Services\FeatureSwitches;
use App\Services\Notification\NotificationService;
use App\Services\Order\OrderService;
use App\Services\Order\StageTemplateService;
use GraphQL\Error\Error;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class OrderAssignmentService
{
    public const NO_PERMISSION = "You don't have permission to assign work in this atelier";

    public const NOT_FOUND = 'Order not found';

    public const NOT_MEMBER = "That person isn't in this atelier";

    public const CLOSED = 'This order is closed';

    public const NO_LONGER_ON = 'That person is no longer on this order';

    public const NEEDS_DESIGNER_PROFILE = 'NEEDS_DESIGNER_PROFILE';

    public const PICK_ONE_STAGE = 'Pick one stage';

    public const UNKNOWN_STAGE = "That stage isn't on this order";

    public const NOT_ON_STAGE = 'Only the person on the current stage can hand it off.';

    public const LAST_STAGE = 'This is the last stage. The designer marks the order delivered.';

    public const CLOSED_STATUSES = [OrderStatus::Delivered, OrderStatus::Cancelled, OrderStatus::Declined];

    public function __construct(
        private readonly AtelierService $ateliers,
        private readonly FeatureSwitches $features,
        private readonly NotificationService $notifications,
        private readonly OrderService $orders,
    ) {}

    /**
     * Production work needs a designer profile, whatever the member's role allows.
     */
    public function ensureCanTakeWork(User $user): void
    {
        if (! $user->isDesigner()) {
            throw new Error(
                message: self::nameOf($user).' needs a designer profile to take production work',
                extensions: ['code' => self::NEEDS_DESIGNER_PROFILE],
            );
        }
    }

    /**
     * Put a member on an atelier order with their task. Several members can
     * be on one order; each member once at a time.
     */
    public function assign(
        string $orderId,
        User $actor,
        string $userId,
        string $instructions,
        ?string $stepId = null,
        ?OrderStatus $stage = null,
    ): OrderAssignment {
        [$order, $atelier] = $this->authorize($orderId, $actor);
        $step = $this->stageOf($order, $stepId, $stage);

        $assignee = $this->receiver($atelier, $userId);

        $assignment = DB::transaction(function () use ($order, $atelier, $actor, $assignee, $instructions, $step, $stage): OrderAssignment {
            Order::query()->whereKey($order->id)->lockForUpdate()->first();
            $this->ensureNotOnOrder($order, $assignee);

            $assignment = $order->assignments()->create([
                'user_id' => $assignee->id,
                'assigned_by' => $actor->id,
                'instructions' => trim($instructions),
                'step_id' => $step?->id,
                'stage' => $step === null ? $stage : null,
            ]);

            $this->ateliers->log('atelier.order_assigned', $actor, $atelier, [
                'order_id' => $order->id,
                'user_id' => $assignee->id,
            ]);

            return $assignment;
        });

        $garment = $order->blueprint['garment_type'] ?? 'an order';
        $this->notifications->send(
            $assignee,
            NotificationType::OrderAssigned,
            "New work in {$atelier->name}",
            self::nameOf($actor)." gave you {$garment}: {$assignment->instructions}",
            ['order_id' => $order->id, 'organization_id' => $atelier->id],
            "/orders/{$order->id}",
        );

        return $assignment;
    }

    /**
     * The member on the order's current stage finishes it and hands the next
     * stage to another member with a note: their assignment closes, the
     * order moves one stage on, and the receiver's assignment opens.
     */
    public function handOff(string $assignmentId, User $actor, string $toUserId, string $note): OrderAssignment
    {
        $from = Str::isUuid($assignmentId) ? OrderAssignment::query()->with('order')->find($assignmentId) : null;
        /** @var Order|null $order */
        $order = $from?->order;
        if ($from === null || $order === null || $from->user_id !== $actor->id) {
            throw new Error(self::NOT_ON_STAGE);
        }
        if (in_array($order->status, self::CLOSED_STATUSES, true)) {
            throw new Error(self::CLOSED);
        }
        $atelier = $order->organization_id !== null ? Organization::query()->find($order->organization_id) : null;
        if ($atelier === null) {
            throw new Error(self::NOT_MEMBER);
        }
        if (! $this->features->isOn(FeatureKey::TeamProduction, $actor, $atelier)) {
            throw new Error(FeatureDirective::UNAVAILABLE);
        }
        $receiver = $this->receiver($atelier, $toUserId);
        $note = trim($note);

        [$assignment, $next] = DB::transaction(function () use ($from, $order, $atelier, $actor, $receiver, $note): array {
            $order = Order::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();
            $open = OrderAssignment::query()->open()->whereKey($from->id)->first();
            if ($open === null || ! $this->orders->isCurrentStage($order, $open->step_id, $open->stage)) {
                throw new Error(self::NOT_ON_STAGE);
            }
            $next = $this->orders->nextStage($order);
            if ($next === null) {
                throw new Error(self::LAST_STAGE);
            }
            $this->ensureNotOnOrder($order, $receiver);
            [$status, $step] = $next;

            $open->update(['released_at' => now()]);
            $assignment = $order->assignments()->create([
                'user_id' => $receiver->id,
                'assigned_by' => $actor->id,
                'instructions' => $note,
                'step_id' => $step?->id,
                'stage' => $step === null ? $status : null,
                'handed_from_id' => $open->id,
            ]);
            $this->orders->moveToStage($order, $actor, $status, stepId: $step?->id);

            $this->ateliers->log('atelier.order_handed_off', $actor, $atelier, [
                'order_id' => $order->id,
                'from_user_id' => $actor->id,
                'user_id' => $receiver->id,
            ]);

            return [$assignment, $next];
        });

        $stageName = $next[1]?->name ?? Str::headline($next[0]->value);
        $this->notifications->send(
            $receiver,
            NotificationType::OrderAssigned,
            "{$stageName} handed to you",
            self::nameOf($actor).": {$note}",
            ['order_id' => $order->id, 'organization_id' => $atelier->id],
            "/orders/{$order->id}",
        );

        $finished = $order->steps()->whereKey($from->step_id)->value('name') ?? Str::headline($from->stage->value ?? '');
        foreach ($this->reviewersOf($order, $actor) as $reviewer) {
            if ($reviewer->id === $receiver->id) {
                continue;
            }
            $this->notifications->send(
                $reviewer,
                NotificationType::StageFinished,
                self::nameOf($actor)." finished {$finished}",
                "{$stageName} is with ".self::nameOf($receiver).'.',
                ['order_id' => $order->id, 'organization_id' => $atelier->id],
                "/orders/{$order->id}",
            );
        }

        return $assignment;
    }

    /**
     * Who the viewer may hand the next stage to: members of the order's
     * atelier with a designer profile who aren't on it yet. Empty unless the
     * viewer holds the order's current stage and there is a stage after it.
     *
     * @return list<array{userId: string, name: string}>
     */
    public function handOffCandidates(Order $order, User $viewer): array
    {
        if ($order->organization_id === null || $this->orders->nextStage($order) === null) {
            return [];
        }
        $holdsStage = $order->assignments()->open()->where('user_id', $viewer->id)->get()
            ->contains(fn (OrderAssignment $a): bool => $this->orders->isCurrentStage($order, $a->step_id, $a->stage));
        if (! $holdsStage) {
            return [];
        }
        $onOrder = $order->assignments()->open()->pluck('user_id')->all();

        return OrganizationMember::query()
            ->where('organization_id', $order->organization_id)
            ->whereNotIn('user_id', $onOrder)
            ->whereHas('user.designerProfile')
            ->with('user.designerProfile')
            ->orderBy('joined_at')
            ->get()
            ->map(fn (OrganizationMember $member): array => [
                'userId' => (string) $member->user_id,
                'name' => self::nameOf($member->user),
            ])
            ->values()
            ->all();
    }

    /** Take one person off an order; the others stay on it. */
    public function release(string $assignmentId, User $actor): void
    {
        $assignment = Str::isUuid($assignmentId) ? OrderAssignment::query()->find($assignmentId) : null;
        if ($assignment === null) {
            throw new Error(self::NOT_FOUND);
        }
        [$order, $atelier] = $this->authorize($assignment->order_id, $actor);

        DB::transaction(function () use ($order, $atelier, $actor, $assignment): void {
            Order::query()->whereKey($order->id)->lockForUpdate()->first();

            $open = OrderAssignment::query()->open()->whereKey($assignment->id)->first();
            if ($open === null) {
                throw new Error(self::NO_LONGER_ON);
            }
            $open->update(['released_at' => now()]);

            if ($atelier !== null) {
                $this->ateliers->log('atelier.order_released', $actor, $atelier, [
                    'order_id' => $order->id,
                    'user_id' => $open->user_id,
                ]);
            }
        });
    }

    /**
     * The order's step or production status an assignment covers; neither for the whole order.
     */
    private function stageOf(Order $order, ?string $stepId, ?OrderStatus $stage): ?OrderStep
    {
        if ($stepId !== null && $stage !== null) {
            throw new Error(self::PICK_ONE_STAGE);
        }
        if ($stepId !== null) {
            $step = Str::isUuid($stepId) ? $order->steps()->whereKey($stepId)->first() : null;
            if ($step === null) {
                throw new Error(self::UNKNOWN_STAGE);
            }

            return $step;
        }
        if ($stage !== null && (! in_array($stage, StageTemplateService::PRODUCTION, true) || $order->steps()->exists())) {
            throw new Error(self::UNKNOWN_STAGE);
        }

        return null;
    }

    /** A member of the atelier who can take production work. */
    private function receiver(?Organization $atelier, string $userId): User
    {
        $user = Str::isUuid($userId) ? User::query()->with('designerProfile')->find($userId) : null;
        if ($atelier === null || $user === null || ! $atelier->hasMember($user)) {
            throw new Error(self::NOT_MEMBER);
        }
        $this->ensureCanTakeWork($user);

        return $user;
    }

    private function ensureNotOnOrder(Order $order, User $user): void
    {
        if ($order->assignments()->open()->where('user_id', $user->id)->exists()) {
            throw new Error(self::nameOf($user).' already has this order');
        }
    }

    /**
     * The name members see for each other: the designer name when there is one.
     */
    public static function nameOf(User $user): string
    {
        /** @var DesignerProfile|null $profile */
        $profile = $user->designerProfile;

        return $profile?->display_name ?? $user->first_name ?? 'Member';
    }

    /**
     * Whether the viewer may put people on this order or take them off:
     * assign-work in its atelier, or the designer of an order outside one.
     */
    public function canAssign(Order $order, User $viewer): bool
    {
        if (in_array($order->status, self::CLOSED_STATUSES, true)) {
            return false;
        }
        if ($order->organization_id === null) {
            return $order->designer_id === $viewer->id && $this->features->isOn(FeatureKey::TeamProduction, $viewer);
        }
        $atelier = Organization::query()->find($order->organization_id);

        return $atelier !== null
            && $atelier->allows($viewer, AtelierPermission::AssignWork)
            && $this->features->isOn(FeatureKey::TeamProduction, $viewer, $atelier);
    }

    /**
     * The people who assign work on the order: its designer and the
     * members of its atelier whose role allows it. They hear about
     * check-ins, finished stages and late orders.
     *
     * @return list<User>
     */
    public function reviewersOf(Order $order, ?User $except = null): array
    {
        $atelier = $order->organization_id !== null ? Organization::query()->find($order->organization_id) : null;
        $ids = array_filter([
            $order->designer_id,
            $atelier?->owner_id,
            ...($atelier?->members()->pluck('user_id')->all() ?? []),
        ]);

        return User::query()
            ->with('designerProfile')
            ->whereIn('id', array_unique($ids))
            ->when($except !== null, fn ($query) => $query->whereKeyNot($except->id))
            ->get()
            ->filter(fn (User $user): bool => $this->canAssign($order, $user))
            ->values()
            ->all();
    }

    /** Someone on the order from outside its atelier, or on an order outside any atelier. */
    public function isExternal(Order $order, User $assignee): bool
    {
        if ($order->organization_id === null) {
            return true;
        }
        $atelier = Organization::query()->find($order->organization_id);

        return $atelier === null || ! $atelier->hasMember($assignee);
    }

    /**
     * The order the actor may put people on, with its atelier. An order
     * outside an atelier is managed by its designer alone.
     *
     * @return array{Order, Organization|null}
     */
    public function authorize(string $orderId, User $actor): array
    {
        $order = Str::isUuid($orderId) ? Order::query()->find($orderId) : null;
        if ($order === null) {
            throw new Error(self::NOT_FOUND);
        }

        if ($order->organization_id === null) {
            if ($order->designer_id !== $actor->id) {
                throw new Error(self::NOT_FOUND);
            }
            if (! $this->features->isOn(FeatureKey::TeamProduction, $actor)) {
                throw new Error(FeatureDirective::UNAVAILABLE);
            }
            $atelier = null;
        } else {
            $atelier = $this->ateliers->forMember((string) $order->organization_id, $actor);
            if (! $this->features->isOn(FeatureKey::TeamProduction, $actor, $atelier)) {
                throw new Error(FeatureDirective::UNAVAILABLE);
            }
            if (! $atelier->allows($actor, AtelierPermission::AssignWork)) {
                throw new Error(self::NO_PERMISSION);
            }
        }

        if (in_array($order->status, self::CLOSED_STATUSES, true)) {
            throw new Error(self::CLOSED);
        }

        return [$order, $atelier];
    }
}
