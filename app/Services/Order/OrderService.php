<?php

declare(strict_types=1);

namespace App\Services\Order;

use App\Enums\BlueprintDraftStatus;
use App\Enums\ExternalPaymentStatus;
use App\Enums\OrderStatus;
use App\Enums\OrderUpdateKind;
use App\Enums\PaymentStatus;
use App\Enums\PaymentType;
use App\Models\BlueprintDraft;
use App\Models\Order;
use App\Models\OrderStep;
use App\Models\OrderUpdate;
use App\Models\User;
use App\Services\Blueprint\BlueprintDraftService;
use App\Services\Media\ImageKitService;
use GraphQL\Error\Error;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

class OrderService
{
    /** Status transitions that trigger SMS notifications to external clients. */
    private const NOTIFIABLE_STATUSES = [
        OrderStatus::FabricReady,
        OrderStatus::Ready,
        OrderStatus::Delivered,
        OrderStatus::Cancelled,
    ];

    /**
     * Production steps the designer sets through updateOrderStatus. Every
     * other status has its own flow with its own rules: respondToOrder
     * (confirm / decline, with a price), cancelOrder (refunds), pause /
     * resume (renegotiation draft) and confirmDelivery (client only).
     *
     * @var OrderStatus[]
     */
    private const DESIGNER_PROGRESS_STATUSES = [
        OrderStatus::FabricReady,
        OrderStatus::Cutting,
        OrderStatus::Sewing,
        OrderStatus::Finishing,
        OrderStatus::Ready,
    ];

    /**
     * The last status at which the client may still cancel: no cutting has
     * started, so everything paid is returned.
     *
     * @var OrderStatus[]
     */
    private const CLIENT_CANCELLABLE_STATUSES = [
        OrderStatus::Pending,
        OrderStatus::Confirmed,
        OrderStatus::FabricReady,
    ];

    /**
     * Statuses that leave nothing to negotiate, so an unanswered offer closes.
     *
     * @var OrderStatus[]
     */
    private const NEGOTIATION_ENDS_AT = [
        OrderStatus::Delivered,
        OrderStatus::Cancelled,
        OrderStatus::Declined,
    ];

    /**
     * Allowed state transitions for the order lifecycle. Production may
     * start at any stage, for work picked up from someone else; after that
     * it moves one stage at a time.
     *
     * @var array<string, OrderStatus[]>
     */
    private const ALLOWED_TRANSITIONS = [
        'pending' => [OrderStatus::Confirmed, OrderStatus::Declined, OrderStatus::Cancelled],
        'confirmed' => [
            OrderStatus::FabricReady,
            OrderStatus::Cutting,
            OrderStatus::Sewing,
            OrderStatus::Finishing,
            OrderStatus::Ready,
            OrderStatus::Cancelled,
            OrderStatus::Paused,
        ],
        'fabric_ready' => [OrderStatus::Cutting, OrderStatus::Cancelled, OrderStatus::Paused],
        'cutting' => [OrderStatus::Sewing, OrderStatus::Cancelled],
        'sewing' => [OrderStatus::Finishing, OrderStatus::Cancelled],
        'finishing' => [OrderStatus::Ready, OrderStatus::Cancelled],
        'ready' => [OrderStatus::Delivered, OrderStatus::Cancelled],
        'paused' => [OrderStatus::Confirmed, OrderStatus::Cancelled],
    ];

    public function __construct(
        private readonly ImageKitService $imageKit,
        private readonly OrderNotificationService $notifications,
        private readonly BlueprintDraftService $draftService,
        private readonly OrderRefundClawbackService $refundClawback,
        private readonly StageTemplateService $stageTemplates,
    ) {}

    public function canTransition(OrderStatus $from, OrderStatus $to): bool
    {
        $allowed = self::ALLOWED_TRANSITIONS[$from->value] ?? [];

        return in_array($to, $allowed, true);
    }

    /**
     * Transition an order to a new status and record the update. No actor
     * means Nidlo made the change itself.
     *
     * @throws ValidationException
     */
    public function transition(
        Order $order,
        OrderStatus $to,
        ?User $actor,
        ?string $notes = null,
        ?array $photos = null,
        bool $acceptUnpaidDeposit = false,
        ?OrderStep $step = null,
    ): Order {
        $from = $order->status;

        if (! $this->canTransition($from, $to)) {
            throw ValidationException::withMessages([
                'status' => ["Cannot transition from '{$from->value}' to '{$to->value}'."],
            ]);
        }

        // Soft payment gate: starting production normally requires a recorded
        // deposit, but many designers extend credit, accept offline payment,
        // or front material costs themselves. Block by default with a
        // structured error the client surfaces as a confirmation dialog;
        // when the designer acknowledges the risk we proceed and persist
        // an audit flag on the order_updates row.
        $proceededWithoutDeposit = false;
        if ($from === OrderStatus::Confirmed && in_array($to, StageTemplateService::PRODUCTION, true)) {
            $depositPaid = $order->payments()
                ->where('type', PaymentType::Deposit)
                ->where('status', PaymentStatus::Success)
                ->exists()
                || $order->externalPayments()
                    ->where('status', ExternalPaymentStatus::Confirmed)
                    ->exists();

            if (! $depositPaid && ! $acceptUnpaidDeposit) {
                throw new Error(
                    message: 'Deposit has not been recorded for this order. Confirm to continue anyway.',
                    extensions: ['code' => 'DEPOSIT_NOT_PAID'],
                );
            }

            $proceededWithoutDeposit = ! $depositPaid;
        }

        $order = DB::transaction(function () use ($order, $from, $to, $actor, $notes, $photos, $proceededWithoutDeposit, $step) {
            $updates = ['status' => $to];
            if ($step !== null) {
                $updates['current_step_id'] = $step->id;
            }
            // Stamp the designer-complete moment. Drives onTimeRate
            // (ready_at vs deadline) and lets stats credit the designer
            // for finishing the work even before the client confirms.
            if ($to === OrderStatus::Ready && $order->ready_at === null) {
                $updates['ready_at'] = now();
            }
            $order->update($updates);

            $order->updates()->create([
                'from_status' => $from,
                'to_status' => $to,
                'notes' => $notes,
                'photos' => $photos,
                'updated_by' => $actor?->id,
                'proceeded_without_deposit' => $proceededWithoutDeposit,
                'step_id' => $step?->id,
            ]);

            if (in_array($to, self::NEGOTIATION_ENDS_AT, true)) {
                $order->closeOpenOffer();
            }

            if ($from === OrderStatus::Pending && $to === OrderStatus::Confirmed) {
                $this->stageTemplates->attachDefault($order);
            }

            return $order->refresh();
        });

        // Send SMS notification for key milestones. Pass the actor so
        // the notifier routes the in-app push to the OTHER party - a
        // client confirming delivery should notify the designer, not
        // bounce the alert back at the client who just clicked the button.
        if (in_array($to, self::NOTIFIABLE_STATUSES, true)) {
            $this->notifications->notifyStatusUpdate($order, $to, $actor);
        }

        return $order;
    }

    /**
     * Designer advances the order through production stages.
     *
     * @param  UploadedFile[]|null  $photoFiles
     *
     * @throws ValidationException
     */
    public function updateOrderStatus(
        Order $order,
        User $designer,
        OrderStatus $newStatus,
        ?string $notes = null,
        ?array $photoFiles = null,
        bool $acceptUnpaidDeposit = false,
        ?string $stepId = null,
    ): Order {
        $this->assertDesigner($order, $designer);

        return $this->moveToStage($order, $designer, $newStatus, $notes, $photoFiles, $acceptUnpaidDeposit, $stepId);
    }

    /**
     * Move the order to a production stage on behalf of an actor the caller
     * has already authorized: the designer, or the member handing off the
     * current stage.
     *
     * @param  UploadedFile[]|null  $photoFiles
     *
     * @throws ValidationException
     */
    public function moveToStage(
        Order $order,
        User $actor,
        OrderStatus $newStatus,
        ?string $notes = null,
        ?array $photoFiles = null,
        bool $acceptUnpaidDeposit = false,
        ?string $stepId = null,
    ): Order {
        if ($this->pendingCheckIn($order) !== null) {
            throw new Error(
                message: self::CHECK_IN_PENDING,
                extensions: ['code' => 'CHECK_IN_PENDING'],
            );
        }

        $step = $this->nextStep($order, $stepId);
        if ($step !== null) {
            $newStatus = $step->maps_to;
        }

        if (! in_array($newStatus, self::DESIGNER_PROGRESS_STATUSES, true)) {
            throw ValidationException::withMessages([
                'status' => ['Use the order actions to confirm, decline, pause, cancel or deliver an order.'],
            ]);
        }

        $photos = null;
        if ($photoFiles) {
            $photos = array_map(
                fn (UploadedFile $file) => $this->imageKit->upload($file, 'order-updates')['url'],
                $photoFiles,
            );
        }

        if ($step !== null && $step->maps_to === $order->status) {
            return $this->moveWithinStatus($order, $step, $actor, $notes, $photos);
        }

        return $this->transition($order, $newStatus, $actor, $notes, $photos, $acceptUnpaidDeposit, $step);
    }

    /**
     * The stage after the order's current one: the next of its own steps, or
     * the next of Nidlo's production statuses. Null outside production and at
     * the last stage.
     *
     * @return array{OrderStatus, OrderStep|null}|null
     */
    public function nextStage(Order $order): ?array
    {
        if (! in_array($order->status, StageTemplateService::PRODUCTION, true)) {
            return null;
        }

        $steps = $order->steps()->get();
        if ($steps->isNotEmpty()) {
            $current = $steps->firstWhere('id', $order->current_step_id);
            $next = $current === null
                ? null
                : $steps->first(fn (OrderStep $step): bool => $step->position > $current->position);

            return $next === null ? null : [$next->maps_to, $next];
        }

        $index = array_search($order->status, StageTemplateService::PRODUCTION, true);
        $next = StageTemplateService::PRODUCTION[$index + 1] ?? null;

        return $next === null ? null : [$next, null];
    }

    /** Whether a stage, given as one of the order's steps or as a status, is the one the order is at. */
    public function isCurrentStage(Order $order, ?string $stepId, ?OrderStatus $stage): bool
    {
        if (! in_array($order->status, StageTemplateService::PRODUCTION, true)) {
            return false;
        }
        if ($stepId !== null) {
            return (string) $order->current_step_id === $stepId;
        }

        return $stage !== null && $order->current_step_id === null && $order->status === $stage;
    }

    public const STALE_STEP = 'This order has moved on. Refresh and try again.';

    public const CHECK_IN_PENDING = 'A check-in is waiting for review. Approve it or ask for changes first.';

    /**
     * The check-in on the order's current stage that nobody has approved or
     * sent back yet. Each check-in gets exactly one review, and a new one
     * can't be posted while one waits, so the stage waits whenever it has
     * more check-ins than reviews.
     */
    public function pendingCheckIn(Order $order): ?OrderUpdate
    {
        if (! in_array($order->status, StageTemplateService::PRODUCTION, true)) {
            return null;
        }

        $onStage = $order->updates()
            ->reorder()
            ->whereNotNull('kind')
            ->when(
                $order->current_step_id !== null,
                fn ($q) => $q->where('step_id', $order->current_step_id),
                fn ($q) => $q->whereNull('step_id')->where('to_status', $order->status),
            )
            ->latest('created_at')
            ->get();

        $checkIns = $onStage->where('kind', OrderUpdateKind::CheckIn);

        return $checkIns->count() > $onStage->count() - $checkIns->count() ? $checkIns->first() : null;
    }

    /**
     * For an order on its own stages, the stage the designer is moving to.
     * Production may start at any stage; after that it must be the one right
     * after the current stage, so a double tap or a stale screen can't skip
     * a stage. Null for orders on Nidlo's stages.
     *
     * @throws ValidationException
     */
    private function nextStep(Order $order, ?string $stepId): ?OrderStep
    {
        $steps = $order->steps()->get();
        if ($steps->isEmpty()) {
            return null;
        }

        if ($order->status === OrderStatus::Confirmed) {
            $start = $stepId !== null ? $steps->firstWhere('id', $stepId) : null;
            if ($start === null) {
                throw ValidationException::withMessages(['stepId' => [self::STALE_STEP]]);
            }

            return $start;
        }

        $current = $steps->firstWhere('id', $order->current_step_id);
        $next = $current === null
            ? $steps->first()
            : $steps->first(fn (OrderStep $step): bool => $step->position > $current->position);

        if ($next === null || $stepId === null || (string) $next->id !== $stepId) {
            throw ValidationException::withMessages(['stepId' => [self::STALE_STEP]]);
        }

        return $next;
    }

    /**
     * Move to the next stage when it shares the current status, such as
     * Bead then Press under Finishing: the status, the payment schedule and
     * the texts stay as they are, and the timeline records the stage.
     *
     * @param  list<string>|null  $photos
     */
    private function moveWithinStatus(Order $order, OrderStep $step, User $actor, ?string $notes, ?array $photos): Order
    {
        return DB::transaction(function () use ($order, $step, $actor, $notes, $photos): Order {
            $order->update(['current_step_id' => $step->id]);
            $order->updates()->create([
                'from_status' => $order->status,
                'to_status' => $order->status,
                'notes' => $notes,
                'photos' => $photos,
                'updated_by' => $actor->id,
                'step_id' => $step->id,
            ]);

            return $order->refresh();
        });
    }

    /**
     * Cancel an order and refund everything paid. The client may cancel
     * until fabric is ready; after cutting starts only the designer can
     * cancel (an admin can cancel any order from the admin panel and choose
     * the refund amount there).
     *
     * @throws ValidationException
     */
    public function cancelOrder(Order $order, User $actor, ?string $reason = null): Order
    {
        $this->assertParticipant($order, $actor);

        $isClient = $order->client_id !== null && $order->client_id === $actor->id;

        $order = DB::transaction(function () use ($order, $actor, $reason, $isClient) {
            /** @var Order $locked */
            $locked = Order::query()->lockForUpdate()->findOrFail($order->id);

            if ($isClient && ! in_array($locked->status, self::CLIENT_CANCELLABLE_STATUSES, true)) {
                throw ValidationException::withMessages([
                    'order' => ['Cutting has started, so this order can no longer be cancelled from your side. Message your designer to agree a way forward.'],
                ]);
            }

            $locked->update([
                'cancelled_at' => now(),
                'cancelled_by' => $actor->id,
                'cancel_reason' => $reason,
            ]);

            return $this->transition($locked, OrderStatus::Cancelled, $actor, $reason);
        });

        // Release reference images from ImageKit. The order is now
        // cancelled and won't reference them again. Best-effort: log
        // and move on if ImageKit hiccups, since the cancellation has
        // already committed and blocking on cleanup would strand the
        // user.
        $publicIds = (array) ($order->blueprint['reference_image_public_ids'] ?? []);
        foreach ($publicIds as $publicId) {
            if (is_string($publicId) && $publicId !== '') {
                $this->imageKit->delete($publicId);
            }
        }

        $this->refundEverything($order, 'Order cancelled'.($reason !== null ? ': '.$reason : '.'));

        return $order;
    }

    /**
     * Give an order placed before the response limit was enforced a full
     * window, and tell its designer. False when the order no longer waits.
     */
    public function startResponseWindow(Order $order): bool
    {
        $started = DB::transaction(function () use ($order): bool {
            $waiting = $this->lockAwaitingDesigner($order);
            if ($waiting === null || $waiting->respond_by !== null) {
                return false;
            }

            return $waiting->update(['respond_by' => Order::newResponseDeadline()]);
        });

        if ($started) {
            $this->notifications->notifyResponseNeeded($order);
        }

        return $started;
    }

    /**
     * Decline an order whose designer missed the response window, refund
     * anything paid and tell both sides. False when the order was answered
     * or closed in the meantime.
     */
    public function declineUnanswered(Order $order): bool
    {
        $declined = DB::transaction(function () use ($order): ?Order {
            $waiting = $this->lockAwaitingDesigner($order);
            if ($waiting === null || $waiting->respond_by === null || now()->lessThan($waiting->respond_by)) {
                return null;
            }

            $reason = 'No response within '.config('orders.response_window_hours').' hours.';
            $waiting->update(['decline_reason' => $reason]);

            return $this->transition($waiting, OrderStatus::Declined, null, $reason);
        });

        if ($declined === null) {
            return false;
        }

        $refund = $this->refundEverything($declined, 'Order declined: the designer did not respond in time.');
        $this->notifications->notifyUnansweredDeclined(
            $declined,
            refunding: $refund !== null && $refund['refunded_payments'] + $refund['refunds_pending'] > 0,
        );

        return true;
    }

    /**
     * The order, locked, if it still waits for its designer. The lock is
     * taken first, so an answer saved while waiting for it is seen.
     */
    private function lockAwaitingDesigner(Order $order): ?Order
    {
        Order::query()->whereKey($order->id)->lockForUpdate()->first();

        return Order::query()->whereKey($order->id)->awaitingDesigner()->first();
    }

    /**
     * Refund everything paid on an order that has just closed. The closing
     * stands even when the refund fails, so a failure is logged for finance.
     *
     * @return array{refunded_payments: int, refunds_pending: int, refund_failures: int, clawback_payouts: int, clawback_total_pesewas: int}|null
     */
    private function refundEverything(Order $order, string $reason): ?array
    {
        try {
            return $this->refundClawback->execute($order, $reason);
        } catch (\Throwable $e) {
            Log::error('Refund failed on a closed order', [
                'order_id' => $order->id,
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * Either party pauses an active order to renegotiate. The order
     * status flips to Paused and a BlueprintDraft is created so the
     * two sides can edit blueprint / budget / deadline in the
     * familiar drafts surface before resuming. Same order ID stays;
     * deposits + payments + materials + messages all remain linked
     * because resume folds the draft BACK into this same order.
     *
     * @throws ValidationException
     */
    public function pause(Order $order, User $actor, string $reason): BlueprintDraft
    {
        $this->assertParticipant($order, $actor);

        /** @var OrderStatus $status */
        $status = $order->status;

        if (! $status->isPausable()) {
            throw ValidationException::withMessages([
                'orderId' => ["This order is at the {$status->value} stage and can no longer be paused. Use cancel instead."],
            ]);
        }

        $trimmedReason = trim($reason);
        if ($trimmedReason === '') {
            throw ValidationException::withMessages([
                'reason' => ['A reason is required when pausing an order.'],
            ]);
        }

        $previousStatus = $status;

        return DB::transaction(function () use ($order, $actor, $previousStatus, $trimmedReason): BlueprintDraft {
            $draft = $this->draftService->createForPausedOrder($order, $actor, $trimmedReason);

            $order->update(['status' => OrderStatus::Paused]);

            $order->updates()->create([
                'from_status' => $previousStatus,
                'to_status' => OrderStatus::Paused,
                'notes' => $trimmedReason,
                'updated_by' => $actor->id,
            ]);

            return $draft;
        });
    }

    /**
     * Bring a paused order back to Confirmed with a fresh deadline.
     * The active paused-from draft is folded back in and marked
     * Converted (its converted_order_id points at this same order).
     * Optional overrides let the caller apply any blueprint / budget
     * edits the parties may have made while the order was paused.
     *
     * @param  array<string, mixed>|null  $blueprint
     *
     * @throws ValidationException
     */
    public function resume(
        Order $order,
        User $actor,
        string $newDeadline,
        ?array $blueprint = null,
        ?int $budgetMin = null,
        ?int $budgetMax = null,
        ?string $note = null,
    ): Order {
        $this->assertParticipant($order, $actor);
        $this->assertStatus($order, OrderStatus::Paused);

        try {
            $deadline = Carbon::parse($newDeadline);
        } catch (\Throwable) {
            throw ValidationException::withMessages([
                'deadline' => ['The new deadline is not a valid date.'],
            ]);
        }

        if ($deadline->isPast()) {
            throw ValidationException::withMessages([
                'deadline' => ['The new deadline must be in the future.'],
            ]);
        }

        // Active paused-from draft. There should only ever be one in
        // flight (the pause path is single-shot); if a stale draft
        // somehow lingers we still pick the most recent one.
        $draft = BlueprintDraft::query()
            ->where('paused_from_order_id', $order->id)
            ->where('status', '!=', BlueprintDraftStatus::Converted->value)
            ->latest()
            ->first();

        return DB::transaction(function () use ($order, $actor, $deadline, $blueprint, $budgetMin, $budgetMax, $note, $draft): Order {
            $updates = [
                'status' => OrderStatus::Confirmed,
                'current_step_id' => null,
                'deadline' => $deadline,
            ];

            if ($blueprint !== null) {
                $updates['blueprint'] = $blueprint;
            }
            if ($budgetMin !== null) {
                $updates['budget_min'] = $budgetMin;
            }
            if ($budgetMax !== null) {
                $updates['budget_max'] = $budgetMax;
            }

            $order->update($updates);

            $order->updates()->create([
                'from_status' => OrderStatus::Paused,
                'to_status' => OrderStatus::Confirmed,
                'notes' => $note,
                'updated_by' => $actor->id,
            ]);

            if ($draft !== null) {
                $draft->update([
                    'status' => BlueprintDraftStatus::Converted,
                    'converted_order_id' => $order->id,
                ]);
            }

            return $order->refresh();
        });
    }

    /**
     * Client confirms delivery of a ready order.
     *
     * @throws ValidationException
     */
    public function confirmDelivery(Order $order, User $client): Order
    {
        $this->assertClient($order, $client);
        $this->assertStatus($order, OrderStatus::Ready);

        return DB::transaction(function () use ($order, $client) {
            $order->update(['delivered_at' => now()]);

            return $this->transition($order, OrderStatus::Delivered, $client, 'Client confirmed delivery.');
        });
    }

    /**
     * @throws ValidationException
     */
    private function assertDesigner(Order $order, User $user): void
    {
        if ($order->designer_id !== $user->id) {
            throw ValidationException::withMessages([
                'authorization' => ['Only the assigned designer can perform this action.'],
            ]);
        }
    }

    /**
     * Assert user is the client, or the designer on an internal order with no linked client.
     *
     * @throws ValidationException
     */
    private function assertClient(Order $order, User $user): void
    {
        // On internal orders with no linked client, the designer acts as both parties
        if ($order->client_id === null && $order->is_internal && $order->designer_id === $user->id) {
            return;
        }

        if ($order->client_id !== $user->id) {
            throw ValidationException::withMessages([
                'authorization' => ['Only the client can perform this action.'],
            ]);
        }
    }

    /**
     * @throws ValidationException
     */
    private function assertParticipant(Order $order, User $user): void
    {
        if ($order->client_id === $user->id || $order->designer_id === $user->id) {
            return;
        }

        throw ValidationException::withMessages([
            'authorization' => ['Only participants of this order can perform this action.'],
        ]);
    }

    /**
     * @throws ValidationException
     */
    private function assertStatus(Order $order, OrderStatus $expected): void
    {
        if ($order->status !== $expected) {
            throw ValidationException::withMessages([
                'status' => ["Order must be in '{$expected->value}' status. Current: '{$order->status->value}'."],
            ]);
        }
    }
}
