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

    public const NOBODY = 'Nobody has this order';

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
     * Give an atelier order to a member. Whoever had it is released, so an
     * order has at most one open assignment.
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

            $open = $order->assignments()->open()->first();
            if ($open?->user_id === $assignee->id) {
                throw new Error(self::nameOf($assignee).' already has this order');
            }
            $open?->update(['released_at' => now()]);

            $assignment = $order->assignments()->create([
                'user_id' => $assignee->id,
                'assigned_by' => $actor->id,
                'instructions' => trim($instructions),
            ]);

            $this->ateliers->log(
                $open === null ? 'atelier.order_assigned' : 'atelier.order_reassigned',
                $actor,
                $atelier,
                array_filter([
                    'order_id' => $order->id,
                    'user_id' => $assignee->id,
                    'previous_user_id' => $open?->user_id,
                ]),
            );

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

    /** Take the order back from whoever has it. */
    public function release(string $orderId, User $actor): void
    {
        [$order, $atelier] = $this->authorize($orderId, $actor);

        DB::transaction(function () use ($order, $atelier, $actor): void {
            Order::query()->whereKey($order->id)->lockForUpdate()->first();

            $open = $order->assignments()->open()->first();
            if ($open === null) {
                throw new Error(self::NOBODY);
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
