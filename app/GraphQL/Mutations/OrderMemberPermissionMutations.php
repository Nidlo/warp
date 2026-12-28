<?php

declare(strict_types=1);

namespace App\GraphQL\Mutations;

use App\Enums\AtelierPermission;
use App\Models\AtelierRole;
use App\Models\Order;
use App\Models\OrderAssignment;
use App\Models\OrderMemberPermission;
use App\Models\Organization;
use App\Models\OrganizationMember;
use App\Models\User;
use App\Services\Atelier\AtelierRoleService;
use App\Services\Atelier\AtelierService;
use App\Services\Atelier\OrderAssignmentService;
use App\Services\Atelier\OrderVisibility;
use GraphQL\Error\Error;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final readonly class OrderMemberPermissionMutations
{
    public const BAD_KEY = 'You can only set price, cost book, materials or comments';

    public const NOT_MEMBER = 'That person is not a member of this atelier';

    /** The role shown for someone on the order from outside the atelier. */
    public const OUTSIDE = 'Outside';

    public function __construct(
        private AtelierService $ateliers,
        private OrderVisibility $visibility,
    ) {}

    /**
     * Set or clear one member's access to one part of an atelier order.
     * Needs the manage-roles permission; a non-owner can only allow what
     * they hold themselves, and the owner's access never changes.
     *
     * @param  array{orderId: string, userId: string, permission: string, allowed?: bool|null}  $args
     */
    public function set(mixed $root, array $args): bool
    {
        $actor = $this->viewer();
        $order = Str::isUuid($args['orderId']) ? Order::query()->find($args['orderId']) : null;
        if ($order === null || $order->organization_id === null) {
            throw new Error('Order not found');
        }
        $atelier = $this->ateliers->forMember((string) $order->organization_id, $actor);
        if (! $atelier->allows($actor, AtelierPermission::ManageRoles)) {
            throw new Error(AtelierRoleService::NO_PERMISSION);
        }

        $permission = AtelierPermission::tryFrom($args['permission']);
        if ($permission === null || ! in_array($permission, OrderVisibility::ORDER_KEYS, true)) {
            throw new Error(self::BAD_KEY);
        }
        $userId = $args['userId'];
        $onOrder = $atelier->members()->where('user_id', $userId)->exists()
            || $order->assignments()->open()->where('user_id', $userId)->exists();
        if ((string) $atelier->owner_id === $userId || ! $onOrder) {
            throw new Error(self::NOT_MEMBER);
        }
        $allowed = $args['allowed'] ?? null;
        if ($allowed === true && ! $atelier->isOwnedBy($actor) && ! $atelier->allows($actor, $permission)) {
            throw new Error(AtelierRoleService::NOT_HELD);
        }

        $existing = OrderMemberPermission::query()
            ->where(['order_id' => $order->id, 'user_id' => $userId, 'permission' => $permission->value])
            ->first();
        $before = $existing?->allowed;
        if ($before === $allowed) {
            return true;
        }

        DB::transaction(function () use ($existing, $order, $userId, $permission, $allowed, $actor, $atelier, $before): void {
            if ($allowed === null) {
                $existing?->delete();
            } else {
                OrderMemberPermission::query()->updateOrCreate(
                    ['order_id' => $order->id, 'user_id' => $userId, 'permission' => $permission->value],
                    ['allowed' => $allowed],
                );
            }
            $this->ateliers->log('atelier.order_permission_changed', $actor, $atelier, [
                'order_id' => $order->id,
                'user_id' => $userId,
                'permission' => $permission->value,
                'before' => $before,
                'after' => $allowed,
            ]);
        });
        $this->visibility->forget();

        return true;
    }

    /**
     * @return list<string>
     */
    public function viewerCan(Order $order): array
    {
        $viewer = Auth::user();

        return $viewer instanceof User ? $this->visibility->orderKeys($order, $viewer) : [];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function memberAccess(Order $order): array
    {
        $viewer = Auth::user();
        $atelier = $order->organization_id !== null ? Organization::query()->find($order->organization_id) : null;
        if (! $viewer instanceof User || $atelier === null || ! $atelier->allows($viewer, AtelierPermission::ManageRoles)) {
            return [];
        }

        $overrides = $order->memberPermissions()->get()->groupBy('user_id');

        $members = $atelier->members()
            ->where('user_id', '!=', $atelier->owner_id)
            ->with(['user.designerProfile', 'atelierRole'])
            ->orderBy('joined_at')
            ->get()
            ->filter(fn (OrganizationMember $member): bool => $member->user instanceof User)
            ->map(function (OrganizationMember $member) use ($order, $overrides): array {
                /** @var User $user */
                $user = $member->user;
                /** @var AtelierRole|null $role */
                $role = $member->atelierRole;

                return $this->access($order, $user, $role?->name, $overrides);
            });

        $memberIds = $atelier->members()->pluck('user_id')->push($atelier->owner_id)->all();
        $outsiders = $order->assignments()
            ->open()
            ->whereNotIn('user_id', $memberIds)
            ->with('assignee.designerProfile')
            ->get()
            ->map(fn (OrderAssignment $assignment): ?User => $assignment->assignee)
            ->filter()
            ->unique('id')
            ->map(fn (User $user): array => $this->access($order, $user, self::OUTSIDE, $overrides));

        return $members->concat($outsiders)->values()->all();
    }

    /**
     * @param  Collection<string, Collection<int, OrderMemberPermission>>  $overrides
     * @return array<string, mixed>
     */
    private function access(Order $order, User $user, ?string $roleName, Collection $overrides): array
    {
        return [
            'userId' => $user->id,
            'name' => OrderAssignmentService::nameOf($user),
            'roleName' => $roleName,
            'permissions' => $this->visibility->orderKeys($order, $user),
            'overrides' => ($overrides[$user->id] ?? collect())
                ->map(fn (OrderMemberPermission $row): array => ['permission' => $row->permission, 'allowed' => $row->allowed])
                ->values()
                ->all(),
        ];
    }

    private function viewer(): User
    {
        /** @var User $user */
        $user = Auth::user();

        return $user;
    }
}
