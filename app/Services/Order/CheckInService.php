<?php

declare(strict_types=1);

namespace App\Services\Order;

use App\Enums\FeatureKey;
use App\Enums\NotificationType;
use App\Enums\OrderUpdateKind;
use App\GraphQL\Directives\FeatureDirective;
use App\Models\Order;
use App\Models\OrderAssignment;
use App\Models\OrderStep;
use App\Models\OrderUpdate;
use App\Models\Organization;
use App\Models\User;
use App\Services\Atelier\OrderAssignmentService;
use App\Services\FeatureSwitches;
use App\Services\Media\ImageKitService;
use App\Services\Notification\NotificationService;
use GraphQL\Error\Error;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Check-ins: whoever is on an order shows the work on its current stage,
 * and the people who assign work approve it or send it back. They stay
 * with the team; the client never sees them.
 */
class CheckInService
{
    public const NOT_FOUND = 'Order not found';

    public const NOT_ON_ORDER = "You're not on this order";

    public const NOT_IN_PRODUCTION = 'Check-ins are for orders in production';

    public const ALREADY_PENDING = 'A check-in is already waiting for review';

    public const NO_REVIEW_RIGHTS = "You can't review check-ins on this order";

    public const NOTHING_PENDING = 'No check-in is waiting for review';

    public const NOTE_REQUIRED = 'Say what needs to change';

    public function __construct(
        private readonly OrderService $orders,
        private readonly OrderAssignmentService $assignments,
        private readonly ImageKitService $imageKit,
        private readonly NotificationService $notifications,
        private readonly FeatureSwitches $features,
    ) {}

    public function find(string $orderId): Order
    {
        $order = Str::isUuid($orderId) ? Order::query()->find($orderId) : null;
        if ($order === null) {
            throw new Error(self::NOT_FOUND);
        }

        return $order;
    }

    /**
     * Post a check-in on the order's current stage.
     *
     * @param  list<UploadedFile>  $photoFiles
     */
    public function post(Order $order, User $actor, string $note, array $photoFiles = []): OrderUpdate
    {
        $mine = $this->openAssignment($order, $actor);
        if ($mine === null) {
            throw new Error(self::NOT_ON_ORDER);
        }
        $this->ensureLive($order);
        if ($this->orders->pendingCheckIn($order) !== null) {
            throw new Error(self::ALREADY_PENDING);
        }

        $photos = array_map(
            fn (UploadedFile $file): string => $this->imageKit->upload($file, 'order-updates')['url'],
            $photoFiles,
        );

        $checkIn = DB::transaction(function () use ($order, $actor, $note, $photos): OrderUpdate {
            $order = Order::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();
            if ($this->orders->pendingCheckIn($order) !== null) {
                throw new Error(self::ALREADY_PENDING);
            }

            return $order->updates()->create([
                'from_status' => $order->status,
                'to_status' => $order->status,
                'notes' => trim($note),
                'photos' => $photos === [] ? null : $photos,
                'updated_by' => $actor->id,
                'step_id' => $order->current_step_id,
                'kind' => OrderUpdateKind::CheckIn,
            ]);
        });

        $name = OrderAssignmentService::nameOf($actor);
        foreach ($this->reviewersToTell($order, $actor, $mine) as $reviewer) {
            $this->notifications->send(
                $reviewer,
                NotificationType::OrderCheckIn,
                "Check-in from {$name}",
                $this->stageName($checkIn).': '.$checkIn->notes,
                ['order_id' => $order->id, 'organization_id' => $order->organization_id],
                "/orders/{$order->id}",
            );
        }

        return $checkIn;
    }

    public function approve(Order $order, User $reviewer): OrderUpdate
    {
        return $this->review($order, $reviewer, OrderUpdateKind::Approval, null);
    }

    public function requestChanges(Order $order, User $reviewer, string $note): OrderUpdate
    {
        if (trim($note) === '') {
            throw new Error(self::NOTE_REQUIRED);
        }

        return $this->review($order, $reviewer, OrderUpdateKind::ChangeRequest, trim($note));
    }

    /** Whether the viewer may post a check-in on this order now. */
    public function canPost(Order $order, User $viewer): bool
    {
        return in_array($order->status, StageTemplateService::PRODUCTION, true)
            && $this->openAssignment($order, $viewer) !== null
            && $this->teamProductionOn($order);
    }

    /**
     * The order's designer, a member of its atelier, or anyone who has
     * worked on it: the people who see check-ins.
     */
    public function isTeam(Order $order, User $viewer): bool
    {
        return Order::query()->whereKey($order->id)->workedOnBy($viewer)->exists();
    }

    private function review(Order $order, User $reviewer, OrderUpdateKind $kind, ?string $note): OrderUpdate
    {
        if (! $this->assignments->canAssign($order, $reviewer)) {
            throw new Error(self::NO_REVIEW_RIGHTS);
        }

        [$decision, $checkIn] = DB::transaction(function () use ($order, $reviewer, $kind, $note): array {
            $order = Order::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();
            $checkIn = $this->orders->pendingCheckIn($order);
            if ($checkIn === null) {
                throw new Error(self::NOTHING_PENDING);
            }

            $decision = $order->updates()->create([
                'from_status' => $order->status,
                'to_status' => $order->status,
                'notes' => $note,
                'updated_by' => $reviewer->id,
                'step_id' => $checkIn->step_id,
                'kind' => $kind,
            ]);

            return [$decision, $checkIn];
        });

        $poster = User::query()->find($checkIn->updated_by);
        if ($poster !== null && $poster->id !== $reviewer->id) {
            $name = OrderAssignmentService::nameOf($reviewer);
            $approved = $kind === OrderUpdateKind::Approval;
            $this->notifications->send(
                $poster,
                NotificationType::OrderCheckIn,
                $approved ? 'Check-in approved' : 'Changes requested',
                $approved ? "{$name} approved {$this->stageName($checkIn)}" : "{$name}: {$note}",
                ['order_id' => $order->id, 'organization_id' => $order->organization_id],
                "/orders/{$order->id}",
            );
        }

        return $decision;
    }

    private function ensureLive(Order $order): void
    {
        if (! in_array($order->status, StageTemplateService::PRODUCTION, true)) {
            throw new Error(self::NOT_IN_PRODUCTION);
        }
        if (! $this->teamProductionOn($order)) {
            throw new Error(FeatureDirective::UNAVAILABLE);
        }
    }

    private function teamProductionOn(Order $order): bool
    {
        $designer = User::query()->find($order->designer_id);
        $atelier = $order->organization_id !== null ? Organization::query()->find($order->organization_id) : null;

        return $this->features->isOn(FeatureKey::TeamProduction, $designer, $atelier);
    }

    private function openAssignment(Order $order, User $user): ?OrderAssignment
    {
        return $order->assignments()->open()->where('user_id', $user->id)->first();
    }

    /**
     * The order's designer and whoever put the poster on it, when they may review.
     *
     * @return list<User>
     */
    private function reviewersToTell(Order $order, User $poster, OrderAssignment $assignment): array
    {
        return User::query()
            ->with('designerProfile')
            ->whereIn('id', array_filter([$order->designer_id, $assignment->assigned_by]))
            ->whereKeyNot($poster->id)
            ->get()
            ->filter(fn (User $user): bool => $this->assignments->canAssign($order, $user))
            ->values()
            ->all();
    }

    private function stageName(OrderUpdate $update): string
    {
        $step = $update->step_id !== null ? OrderStep::query()->find($update->step_id) : null;

        return $step?->name ?? Str::headline($update->to_status_value);
    }
}
