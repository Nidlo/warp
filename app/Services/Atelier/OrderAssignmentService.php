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
use App\Models\Organization;
use App\Models\User;
use App\Services\FeatureSwitches;
use App\Services\Notification\NotificationService;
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

    public const CLOSED_STATUSES = [OrderStatus::Delivered, OrderStatus::Cancelled, OrderStatus::Declined];

    public function __construct(
        private readonly AtelierService $ateliers,
        private readonly FeatureSwitches $features,
        private readonly NotificationService $notifications,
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
    public function assign(string $orderId, User $actor, string $userId, string $instructions): OrderAssignment
    {
        [$order, $atelier] = $this->authorize($orderId, $actor);

        $assignee = Str::isUuid($userId) ? User::query()->with('designerProfile')->find($userId) : null;
        if ($assignee === null || ! $atelier->hasMember($assignee)) {
            throw new Error(self::NOT_MEMBER);
        }
        $this->ensureCanTakeWork($assignee);

        $assignment = DB::transaction(function () use ($order, $atelier, $actor, $assignee, $instructions): OrderAssignment {
            Order::query()->whereKey($order->id)->lockForUpdate()->first();

            if ($order->assignments()->open()->where('user_id', $assignee->id)->exists()) {
                throw new Error(self::nameOf($assignee).' already has this order');
            }

            $assignment = $order->assignments()->create([
                'user_id' => $assignee->id,
                'assigned_by' => $actor->id,
                'instructions' => trim($instructions),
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

    /** Take one member off an order; the others stay on it. */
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

            $this->ateliers->log('atelier.order_released', $actor, $atelier, [
                'order_id' => $order->id,
                'user_id' => $open->user_id,
            ]);
        });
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
     * @return array{Order, Organization}
     */
    private function authorize(string $orderId, User $actor): array
    {
        $order = Str::isUuid($orderId) ? Order::query()->find($orderId) : null;
        if ($order === null || $order->organization_id === null) {
            throw new Error(self::NOT_FOUND);
        }
        $atelier = $this->ateliers->forMember((string) $order->organization_id, $actor);
        if (! $this->features->isOn(FeatureKey::TeamProduction, $actor, $atelier)) {
            throw new Error(FeatureDirective::UNAVAILABLE);
        }
        if (! $atelier->allows($actor, AtelierPermission::AssignWork)) {
            throw new Error(self::NO_PERMISSION);
        }
        if (in_array($order->status, self::CLOSED_STATUSES, true)) {
            throw new Error(self::CLOSED);
        }

        return [$order, $atelier];
    }
}
