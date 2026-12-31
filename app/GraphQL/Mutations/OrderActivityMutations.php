<?php

declare(strict_types=1);

namespace App\GraphQL\Mutations;

use App\Models\Order;
use App\Models\User;
use App\Services\Order\OrderActivityService;
use GraphQL\Error\Error;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;

final readonly class OrderActivityMutations
{
    public function __construct(private OrderActivityService $activities) {}

    /**
     * @param  array{orderId: string, note: string}  $args
     * @return array<string, mixed>
     */
    public function logCall(mixed $root, array $args): array
    {
        /** @var User $viewer */
        $viewer = Auth::user();
        $order = Str::isUuid($args['orderId']) ? Order::query()->find($args['orderId']) : null;
        if ($order === null) {
            throw new Error(OrderActivityService::NOT_ON_ORDER);
        }
        $activity = $this->activities->logCall($order, $viewer, $args['note']);

        $entry = collect($this->activities->feed($order, $viewer) ?? [])
            ->firstWhere('id', 'activity:'.$activity->id);
        if ($entry === null) {
            throw new Error(OrderActivityService::NOT_ON_ORDER);
        }

        return $entry;
    }

    /**
     * @return list<array<string, mixed>>|null
     */
    public function feed(Order $order): ?array
    {
        $viewer = Auth::user();

        return $viewer instanceof User ? $this->activities->feed($order, $viewer) : null;
    }
}
