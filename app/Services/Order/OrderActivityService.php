<?php

declare(strict_types=1);

namespace App\Services\Order;

use App\Enums\AtelierPermission;
use App\Enums\OrderActivityKind;
use App\Enums\OrderStatus;
use App\Models\Order;
use App\Models\OrderActivity;
use App\Models\OrderAssignment;
use App\Models\OrderStep;
use App\Models\OrderUpdate;
use App\Models\User;
use App\Services\Atelier\OrderAssignmentService;
use App\Services\Atelier\OrderVisibility;
use GraphQL\Error\Error;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * The team's order timeline: edits with their values before and after,
 * calls logged outside the app, and the stage moves, check-ins and
 * assignments already on record, cut down to what the viewer may see.
 * Entries are only ever added.
 */
class OrderActivityService
{
    public const NOT_ON_ORDER = "You're not on this order";

    public const NOTE_REQUIRED = 'Write what the call was about';

    /**
     * Snapshot keys an order edit can change, with the entry each one writes.
     *
     * @var array<string, array{OrderActivityKind, string|null}>
     */
    private const FIELDS = [
        'garment_type' => [OrderActivityKind::BlueprintEdited, 'Garment type'],
        'description' => [OrderActivityKind::BlueprintEdited, 'Description'],
        'fabric_types' => [OrderActivityKind::BlueprintEdited, 'Fabric types'],
        'additional_details' => [OrderActivityKind::BlueprintEdited, 'Additional details'],
        'reference_images' => [OrderActivityKind::BlueprintEdited, 'Reference images'],
        'budget' => [OrderActivityKind::BudgetChanged, null],
        'price' => [OrderActivityKind::PriceChanged, null],
        'deadline' => [OrderActivityKind::DeadlineChanged, null],
        'start' => [OrderActivityKind::StartChanged, null],
        'client_name' => [OrderActivityKind::ClientChanged, 'Client name'],
        'client_phone' => [OrderActivityKind::ClientChanged, 'Client phone'],
        'client_account' => [OrderActivityKind::ClientChanged, 'Client account'],
    ];

    public function __construct(private readonly OrderVisibility $visibility) {}

    public function record(
        Order $order,
        User $actor,
        OrderActivityKind $kind,
        ?string $subject = null,
        mixed $before = null,
        mixed $after = null,
        ?string $note = null,
    ): OrderActivity {
        return $order->activities()->create([
            'actor_id' => $actor->id,
            'kind' => $kind,
            'subject' => $subject,
            'before' => $before,
            'after' => $after,
            'note' => $note,
        ]);
    }

    public function logCall(Order $order, User $actor, string $note): OrderActivity
    {
        if (! Order::query()->whereKey($order->id)->workedOnBy($actor)->exists()) {
            throw new Error(self::NOT_ON_ORDER);
        }
        if (trim($note) === '') {
            throw new Error(self::NOTE_REQUIRED);
        }

        return $this->record($order, $actor, OrderActivityKind::CallLogged, note: trim($note));
    }

    /**
     * The values an order edit can change, to compare before and after it.
     *
     * @return array<string, mixed>
     */
    public function snapshot(Order $order): array
    {
        $blueprint = $order->blueprint ?? [];
        $client = $order->client_id !== null ? User::query()->find($order->client_id) : null;

        return [
            'garment_type' => $blueprint['garment_type'] ?? null,
            'description' => $blueprint['description'] ?? null,
            'fabric_types' => $blueprint['fabric_types'] ?? null,
            'additional_details' => $blueprint['additional_details'] ?? null,
            'reference_images' => count((array) ($blueprint['reference_images'] ?? [])),
            'budget' => [$order->budget_min, $order->budget_max],
            'price' => $order->confirmed_price,
            'deadline' => $order->deadline !== null ? Carbon::parse($order->deadline)->toDateString() : null,
            'start' => $order->deadline_start !== null ? Carbon::parse($order->deadline_start)->toDateString() : null,
            'client_name' => $order->client_name,
            'client_phone' => $order->client_phone,
            'client_account' => $client?->getAttribute('full_name'),
        ];
    }

    /**
     * One entry for each value an edit actually changed.
     *
     * @param  array<string, mixed>  $before  from snapshot() taken before the edit
     */
    public function recordChanges(Order $order, User $actor, array $before): void
    {
        $after = $this->snapshot($order);
        foreach (self::FIELDS as $key => [$kind, $subject]) {
            if (($before[$key] ?? null) !== ($after[$key] ?? null)) {
                $this->record($order, $actor, $kind, $subject, $before[$key] ?? null, $after[$key] ?? null);
            }
        }
    }

    /**
     * The order's timeline for its team, newest first; null for anyone else.
     *
     * @return list<array<string, mixed>>|null
     */
    public function feed(Order $order, User $viewer): ?array
    {
        if (! Order::query()->whereKey($order->id)->workedOnBy($viewer)->exists()) {
            return null;
        }

        $can = fn (AtelierPermission $permission): bool => $this->visibility->allows($order, $viewer, $permission);
        $gates = [
            'price' => $can(AtelierPermission::SeePrice),
            'cost' => $can(AtelierPermission::SeeCostBook),
            'materials' => $can(AtelierPermission::SeeMaterials),
            'comments' => $can(AtelierPermission::SeeComments),
        ];

        $entries = [
            ...$this->fromUpdates($order),
            ...$this->fromAssignments($order),
            ...$this->fromActivities($order),
        ];
        usort($entries, fn (array $a, array $b): int => $a['createdAt'] <=> $b['createdAt']);

        return array_map(fn (array $entry): array => $this->redact($entry, $gates), array_reverse($entries));
    }

    /** @return list<array<string, mixed>> */
    private function fromUpdates(Order $order): array
    {
        $updates = OrderUpdate::query()
            ->where('order_id', $order->id)
            ->with(['step', 'updatedBy.designerProfile'])
            ->get();

        $entries = [];
        foreach ($updates as $update) {
            /** @var OrderStep|null $step */
            $step = $update->step;
            $stage = $step?->name ?? $this->statusName($update->to_status);
            $kind = match ($update->kind?->value) {
                'check_in' => OrderActivityKind::CheckIn,
                'approval' => OrderActivityKind::Approval,
                'change_request' => OrderActivityKind::ChangeRequest,
                default => $update->from_status !== $update->to_status || $update->step_id !== null
                    ? OrderActivityKind::StageMoved
                    : null,
            };
            if ($kind === null) {
                continue;
            }

            $entries[] = $this->entry(
                'update:'.$update->id,
                $kind,
                $update->updatedBy,
                $update->created_at,
                subject: $stage,
                before: $kind === OrderActivityKind::StageMoved && $update->from_status !== $update->to_status
                    ? $this->statusName($update->from_status)
                    : null,
                after: $kind === OrderActivityKind::StageMoved ? $stage : null,
                note: $update->notes,
            );
        }

        return $entries;
    }

    /** @return list<array<string, mixed>> */
    private function fromAssignments(Order $order): array
    {
        $assignments = OrderAssignment::query()
            ->where('order_id', $order->id)
            ->with(['assignee.designerProfile', 'assigner.designerProfile', 'step'])
            ->get();
        $handedOn = $assignments->pluck('handed_from_id')->filter()->all();

        $entries = [];
        foreach ($assignments as $assignment) {
            /** @var User|null $assignee */
            $assignee = $assignment->assignee;
            $name = $assignee !== null ? OrderAssignmentService::nameOf($assignee) : 'Member';
            $handedFrom = $assignment->handed_from_id !== null
                ? $assignments->firstWhere('id', $assignment->handed_from_id)
                : null;

            $entries[] = $this->entry(
                'assignment:'.$assignment->id,
                $handedFrom !== null ? OrderActivityKind::HandedOff : OrderActivityKind::Assigned,
                $assignment->assigner,
                $assignment->created_at,
                subject: $name,
                before: $handedFrom !== null ? $this->assignmentStage($handedFrom) : null,
                after: $this->assignmentStage($assignment),
            );

            if ($assignment->released_at !== null && ! in_array($assignment->id, $handedOn, true)) {
                $entries[] = $this->entry(
                    'release:'.$assignment->id,
                    OrderActivityKind::Released,
                    null,
                    $assignment->released_at,
                    subject: $name,
                );
            }
        }

        return $entries;
    }

    /** @return list<array<string, mixed>> */
    private function fromActivities(Order $order): array
    {
        return $order->activities()
            ->with('actor.designerProfile')
            ->orderBy('created_at')
            ->get()
            ->map(fn (OrderActivity $activity): array => $this->entry(
                'activity:'.$activity->id,
                $activity->kind,
                $activity->actor,
                $activity->created_at,
                subject: $activity->subject,
                before: $this->text($activity->before),
                after: $this->text($activity->after),
                note: $activity->note,
            ))
            ->values()
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    private function entry(
        string $id,
        OrderActivityKind $kind,
        mixed $actor,
        Carbon $at,
        ?string $subject = null,
        ?string $before = null,
        ?string $after = null,
        ?string $note = null,
    ): array {
        return [
            'id' => $id,
            'kind' => $kind,
            'actorName' => $actor instanceof User ? OrderAssignmentService::nameOf($actor) : null,
            'createdAt' => $at,
            'subject' => $subject,
            'before' => $before,
            'after' => $after,
            'note' => $note,
            'hidden' => false,
        ];
    }

    /**
     * Remove what the viewer's permissions on the order keep from them.
     *
     * @param  array<string, mixed>  $entry
     * @param  array{price: bool, cost: bool, materials: bool, comments: bool}  $gates
     * @return array<string, mixed>
     */
    private function redact(array $entry, array $gates): array
    {
        /** @var OrderActivityKind $kind */
        $kind = $entry['kind'];

        if ($kind->isMoney() && ! $gates['price']) {
            $entry = [...$entry, 'before' => null, 'after' => null, 'hidden' => true];
        }
        if ($kind->isCostBook()) {
            if (! $gates['materials']) {
                $entry = [...$entry, 'subject' => null, 'hidden' => true];
            }
            if (! $gates['cost'] && $kind !== OrderActivityKind::ItemPurchased) {
                $entry = [...$entry, 'after' => null, 'hidden' => true];
            }
        }
        if (! $gates['comments']) {
            $entry['note'] = null;
        }
        $entry['kind'] = $kind->value;

        return $entry;
    }

    private function assignmentStage(OrderAssignment $assignment): ?string
    {
        /** @var OrderStep|null $step */
        $step = $assignment->step;

        return $step?->name ?? ($assignment->stage !== null ? $this->statusName($assignment->stage) : null);
    }

    private function statusName(OrderStatus $status): string
    {
        return Str::headline($status->value);
    }

    /** Stored values as the strings the timeline shows: lists joined, money as pesewas digits. */
    private function text(mixed $value): ?string
    {
        return match (true) {
            $value === null => null,
            is_bool($value) => $value ? 'true' : 'false',
            is_scalar($value) => (string) $value,
            is_array($value) && array_is_list($value) && array_filter($value, fn ($v) => ! is_scalar($v) && $v !== null) === [] => implode(', ', array_map(fn ($v) => (string) $v, $value)),
            default => (string) json_encode($value),
        };
    }
}
