<?php

declare(strict_types=1);

namespace App\Services\Atelier;

use App\Enums\AtelierPermission;
use App\Enums\OrderUpdateKind;
use App\Models\Order;
use App\Models\OrderAssignment;
use App\Models\OrderUpdate;
use App\Models\Organization;
use App\Models\OrganizationMember;
use App\Models\User;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use GraphQL\Error\Error;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

/**
 * How each member's work went over a date range, read from assignments and
 * check-in reviews on the atelier's orders.
 */
class AtelierInsightsService
{
    public const NO_ACCESS = "You don't have access to insights for this atelier";

    public const BAD_RANGE = 'Pick a range of up to a year';

    private const MAX_DAYS = 366;

    private const CACHE_SECONDS = 600;

    /**
     * Both days count in full. The permission is checked before the cache,
     * so one viewer's result can be served to another who may see it.
     *
     * @return list<array{userId: string, name: string, started: int, openNow: int, finished: int, avgStepHours: float|null, onTimeRate: float|null, changesRequested: int}>
     */
    public function forRange(Organization $atelier, User $viewer, CarbonInterface $from, CarbonInterface $to): array
    {
        if (! $atelier->allows($viewer, AtelierPermission::SeeInsights)) {
            throw new Error(self::NO_ACCESS);
        }

        $start = CarbonImmutable::instance($from)->startOfDay();
        $end = CarbonImmutable::instance($to)->endOfDay();
        if ($start->gt($end) || $start->diffInDays($end) > self::MAX_DAYS) {
            throw new Error(self::BAD_RANGE);
        }

        return Cache::remember(
            "atelier-insights:{$atelier->id}:{$start->toDateString()}:{$end->toDateString()}",
            self::CACHE_SECONDS,
            fn (): array => $this->build($atelier, $start, $end),
        );
    }

    /**
     * @return list<array{userId: string, name: string, started: int, openNow: int, finished: int, avgStepHours: float|null, onTimeRate: float|null, changesRequested: int}>
     */
    private function build(Organization $atelier, CarbonImmutable $start, CarbonImmutable $end): array
    {
        $work = $this->assignments($atelier, $start, $end)->groupBy('user_id');
        $changes = $this->changesRequested($atelier, $start, $end);

        $rows = [];
        foreach ($atelier->members()->with('user.designerProfile')->orderBy('joined_at')->get() as $member) {
            /** @var OrganizationMember $member */
            $user = $member->user;
            if (! $user instanceof User) {
                continue;
            }
            /** @var Collection<int, OrderAssignment> $mine */
            $mine = $work->get($user->id, collect());
            $finished = $mine->filter(fn (OrderAssignment $a): bool => $this->endedAt($a)?->betweenIncluded($start, $end) ?? false);

            $rows[] = [
                'userId' => $user->id,
                'name' => OrderAssignmentService::nameOf($user),
                'started' => $mine->filter(fn (OrderAssignment $a): bool => $a->created_at->betweenIncluded($start, $end))->count(),
                'openNow' => $mine->filter(fn (OrderAssignment $a): bool => $this->isOpen($a))->count(),
                'finished' => $finished->count(),
                'avgStepHours' => $this->averageHours($finished),
                'onTimeRate' => $this->onTimeRate($finished),
                'changesRequested' => $changes[$user->id] ?? 0,
            ];
        }

        return $rows;
    }

    /** @return Collection<int, OrderAssignment> */
    private function assignments(Organization $atelier, CarbonImmutable $start, CarbonImmutable $end): Collection
    {
        return OrderAssignment::query()
            ->whereIn('order_id', $this->orderIds($atelier))
            ->where(fn (Builder $query) => $query
                ->whereBetween('created_at', [$start, $end])
                ->orWhereBetween('released_at', [$start, $end])
                ->orWhereNull('released_at'))
            ->with('order')
            ->get()
            ->toBase();
    }

    /**
     * When the work ended: at its release or hand-off, else when the order
     * was ready or delivered. Nobody releases the last stage, so without the
     * order's own dates it would stay open for good.
     */
    private function endedAt(OrderAssignment $assignment): ?Carbon
    {
        if ($assignment->released_at !== null) {
            return $assignment->released_at;
        }

        foreach ([$assignment->order?->ready_at, $assignment->order?->delivered_at] as $date) {
            if ($date !== null && Carbon::parse($date)->gte($assignment->created_at)) {
                return Carbon::parse($date);
            }
        }

        return null;
    }

    private function isOpen(OrderAssignment $assignment): bool
    {
        return $this->endedAt($assignment) === null
            && ! in_array($assignment->order?->status, OrderAssignmentService::CLOSED_STATUSES, true);
    }

    /** @param  Collection<int, OrderAssignment>  $finished */
    private function averageHours(Collection $finished): ?float
    {
        $average = $finished->avg(fn (OrderAssignment $a): float => $a->created_at->diffInMinutes($this->endedAt($a)) / 60);

        return $average === null ? null : round((float) $average, 1);
    }

    /**
     * A deadline is a day, so work finished at any time on it is on time.
     *
     * @param  Collection<int, OrderAssignment>  $finished
     */
    private function onTimeRate(Collection $finished): ?float
    {
        if ($finished->isEmpty()) {
            return null;
        }

        $onTime = $finished->filter(
            fn (OrderAssignment $a): bool => $this->endedAt($a)?->lte(Carbon::parse($a->order?->deadline)->endOfDay()) ?? false,
        );

        return round($onTime->count() / $finished->count(), 4);
    }

    /**
     * Change requests per member who posted the check-in: each one answers
     * the latest check-in before it on the same order.
     *
     * @return array<string, int>
     */
    private function changesRequested(Organization $atelier, CarbonImmutable $start, CarbonImmutable $end): array
    {
        $sentBack = OrderUpdate::query()
            ->whereIn('order_id', $this->orderIds($atelier))
            ->where('kind', OrderUpdateKind::ChangeRequest->value)
            ->whereBetween('created_at', [$start, $end])
            ->select('order_id');

        $updates = OrderUpdate::query()
            ->whereIn('order_id', $sentBack)
            ->whereIn('kind', [OrderUpdateKind::CheckIn->value, OrderUpdateKind::ChangeRequest->value])
            ->where('created_at', '<=', $end)
            ->orderBy('created_at')
            ->orderByDesc('kind')
            ->get(['id', 'order_id', 'kind', 'updated_by', 'created_at']);

        $posters = [];
        $counts = [];
        foreach ($updates as $update) {
            if ($update->kind === OrderUpdateKind::CheckIn) {
                $posters[$update->order_id] = $update->updated_by;

                continue;
            }
            $poster = $posters[$update->order_id] ?? null;
            if ($poster !== null && $update->created_at?->gte($start)) {
                $counts[$poster] = ($counts[$poster] ?? 0) + 1;
            }
        }

        return $counts;
    }

    /** @return Builder<Order> */
    private function orderIds(Organization $atelier): Builder
    {
        return Order::query()->where('organization_id', $atelier->id)->select('id');
    }
}
