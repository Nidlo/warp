<?php

declare(strict_types=1);

namespace App\Services\Atelier;

use App\Enums\AtelierPermission;
use App\Models\AtelierRole;
use App\Models\Order;
use App\Models\OrderMemberPermission;
use App\Models\Organization;
use App\Models\User;

/**
 * Which parts of an order a viewer may read. The client, the order's
 * designer and the atelier owner see everything; any other member sees
 * what the owner set on that order, else what their role allows. Someone
 * from outside the atelier, or anyone else on an order outside one, sees
 * what was set on that order, else materials and comments only.
 *
 * Lookups are kept on the current request, so a list of orders costs a
 * fixed number of queries per atelier and viewer, not per order.
 */
final class OrderVisibility
{
    private const CACHE = 'order_visibility';

    /** The keys a per-order override may set. */
    public const ORDER_KEYS = [
        AtelierPermission::SeePrice,
        AtelierPermission::SeeCostBook,
        AtelierPermission::SeeMaterials,
        AtelierPermission::SeeComments,
    ];

    /** What someone from outside sees on an order when nothing was set for them. */
    public const EXTERNAL_KEYS = [
        AtelierPermission::SeeMaterials,
        AtelierPermission::SeeComments,
    ];

    public function allows(Order $order, User $viewer, AtelierPermission $permission): bool
    {
        if ($this->seesEverything($order, $viewer)) {
            return true;
        }

        $override = $this->overrides($viewer)[$order->id][$permission->value] ?? null;
        if ($override !== null) {
            return $override;
        }

        $atelier = $order->organization_id !== null ? $this->atelier((string) $order->organization_id) : null;
        if ($atelier === null || ! $this->isMember($atelier, $viewer)) {
            return in_array($permission, self::EXTERNAL_KEYS, true);
        }

        return in_array($permission->value, $this->rolePermissions($atelier->id, $viewer), true);
    }

    /**
     * The per-order keys the viewer holds on this order.
     *
     * @return list<string>
     */
    public function orderKeys(Order $order, User $viewer): array
    {
        $keys = [];
        foreach (self::ORDER_KEYS as $permission) {
            if ($this->allows($order, $viewer, $permission)) {
                $keys[] = $permission->value;
            }
        }

        return $keys;
    }

    public function seesEverything(Order $order, User $viewer): bool
    {
        if ($order->client_id === $viewer->id || $order->designer_id === $viewer->id) {
            return true;
        }
        $atelier = $order->organization_id !== null ? $this->atelier((string) $order->organization_id) : null;

        return $atelier !== null && $atelier->isOwnedBy($viewer);
    }

    /** Keep an order already in hand, so its items and updates don't load it again. */
    public function remember(Order $order): Order
    {
        $cache = request()->attributes->get(self::CACHE, []);
        $cache['order:'.$order->id] = $order;
        request()->attributes->set(self::CACHE, $cache);

        return $order;
    }

    /** The order a cost-book item or update belongs to, looked up once per request. */
    public function order(string $id): ?Order
    {
        return $this->cached('order:'.$id, fn (): ?Order => Order::query()->find($id));
    }

    /** Drop what this request has looked up, after a role or override changes. */
    public function forget(): void
    {
        request()->attributes->remove(self::CACHE);
    }

    /**
     * @return array<string, array<string, bool>>
     */
    private function overrides(User $viewer): array
    {
        return $this->cached('overrides:'.$viewer->id, function () use ($viewer): array {
            $byOrder = [];
            foreach (OrderMemberPermission::query()->where('user_id', $viewer->id)->get() as $row) {
                $byOrder[$row->order_id][$row->permission] = $row->allowed;
            }

            return $byOrder;
        });
    }

    private function isMember(Organization $atelier, User $viewer): bool
    {
        return $this->cached('member:'.$atelier->id.':'.$viewer->id, fn (): bool => $atelier->hasMember($viewer));
    }

    /**
     * @return list<string>
     */
    private function rolePermissions(string $atelierId, User $viewer): array
    {
        return $this->cached('role:'.$atelierId.':'.$viewer->id, function () use ($atelierId, $viewer): array {
            $atelier = $this->atelier($atelierId);
            if ($atelier === null) {
                return [];
            }
            /** @var AtelierRole|null $role */
            $role = AtelierRole::query()
                ->whereIn('id', $atelier->members()->where('user_id', $viewer->id)->select('atelier_role_id'))
                ->first();

            return $role?->permissions ?? [];
        });
    }

    private function atelier(string $id): ?Organization
    {
        return $this->cached('atelier:'.$id, fn (): ?Organization => Organization::query()->find($id));
    }

    /**
     * @template T
     *
     * @param  callable(): T  $load
     * @return T
     */
    private function cached(string $key, callable $load): mixed
    {
        $cache = request()->attributes->get(self::CACHE, []);
        if (! array_key_exists($key, $cache)) {
            $cache[$key] = $load();
            request()->attributes->set(self::CACHE, $cache);
        }

        return $cache[$key];
    }
}
