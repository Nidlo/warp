<?php

declare(strict_types=1);

namespace App\Services\Dispute;

use App\Concerns\LogsAdminActions;
use App\Enums\DisputeResolution;
use App\Enums\DisputeStatus;
use App\Enums\NotificationType;
use App\Models\Dispute;
use App\Models\Order;
use App\Models\User;
use App\Services\Notification\NotificationService;
use App\Services\Order\OrderRefundClawbackService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * AD-NIDLO-DISPUTE-01..06 - Dispute lifecycle. open → investigate → resolve → close.
 * resolve() with Refund/PartialRefund cascades through OrderRefundClawbackService
 * (shared with the OrderResource refund admin action) and fanouts a notification
 * to both client + designer via the existing NotificationService. Every transition
 * is audit-logged.
 */
class DisputeService
{
    use LogsAdminActions;

    public function __construct(
        private readonly OrderRefundClawbackService $refundClawback,
        private readonly NotificationService $notifications,
    ) {}

    public function openDispute(Order $order, User $opener, string $reason): Dispute
    {
        $dispute = DB::transaction(fn (): Dispute => Dispute::create([
            'order_id' => $order->id,
            'opened_by' => $opener->id,
            'status' => DisputeStatus::Open,
            'reason' => $reason,
            'opened_at' => now(),
            'metadata' => [],
        ]));

        $this->logAsActor($opener, 'dispute.opened', $dispute, [
            'order_id' => $order->id,
            'reason' => $reason,
        ]);

        return $dispute;
    }

    public function assignTo(Dispute $dispute, User $assignee): Dispute
    {
        if ($dispute->isClosed()) {
            throw new RuntimeException('Cannot assign a closed dispute.');
        }

        DB::transaction(function () use ($dispute, $assignee): void {
            $dispute->update([
                'assigned_to' => $assignee->id,
                'status' => DisputeStatus::Investigating,
            ]);
        });

        $this->logAsActor($assignee, 'dispute.assigned', $dispute, [
            'assignee_id' => $assignee->id,
        ]);

        return $dispute->fresh();
    }

    public function resolve(
        Dispute $dispute,
        User $actor,
        DisputeResolution $resolution,
        ?int $amount,
        string $notes,
    ): Dispute {
        if ($dispute->isClosed()) {
            throw new RuntimeException('Cannot resolve a closed dispute.');
        }

        if ($dispute->isResolved()) {
            throw new RuntimeException('Dispute already resolved.');
        }

        $cascadeResult = null;

        if ($resolution === DisputeResolution::PartialRefund && ($amount === null || $amount <= 0)) {
            throw new RuntimeException('A partial refund needs an amount.');
        }

        DB::transaction(function () use ($dispute, $resolution, $amount, $notes): void {
            $dispute->update([
                'status' => DisputeStatus::Resolved,
                'resolution' => $resolution,
                'amount' => $amount,
                'resolution_notes' => $notes,
                'resolved_at' => now(),
            ]);
        });

        // Refund and designer clawback run after the resolution commits, as
        // they call the gateway. A partial refund returns only the chosen
        // amount; a full refund returns everything paid.
        if ($resolution->triggersRefund()) {
            $cascadeResult = $this->refundClawback->execute(
                $dispute->order,
                'Dispute '.$dispute->id.' resolved: '.$resolution->value,
                $resolution === DisputeResolution::PartialRefund ? $amount : null,
            );
        }

        $this->logAsActor($actor, 'dispute.resolved', $dispute, [
            'resolution' => $resolution->value,
            'amount' => $amount,
            'cascade' => $cascadeResult,
        ]);

        // Fanout to both parties; failures don't block the resolution.
        $this->notifyParties($dispute->fresh(), $resolution, $amount);

        return $dispute->fresh();
    }

    public function close(Dispute $dispute, User $actor): Dispute
    {
        if ($dispute->isClosed()) {
            return $dispute;
        }

        DB::transaction(function () use ($dispute): void {
            $dispute->update([
                'status' => DisputeStatus::Closed,
                'closed_at' => now(),
            ]);
        });

        $this->logAsActor($actor, 'dispute.closed', $dispute, []);

        return $dispute->fresh();
    }

    private function notifyParties(Dispute $dispute, DisputeResolution $resolution, ?int $amount): void
    {
        /** @var Order|null $order */
        $order = $dispute->order;
        if ($order === null) {
            return;
        }

        $shortOrderId = substr((string) $order->id, -8);
        $title = 'Dispute resolved';
        $body = sprintf(
            'Your dispute on order #%s has been resolved: %s.',
            $shortOrderId,
            ucwords(str_replace('_', ' ', $resolution->value)),
        );
        if ($amount !== null) {
            $body .= sprintf(' Amount: GHS %s.', number_format($amount / 100, 2));
        }

        $data = [
            'dispute_id' => $dispute->id,
            'order_id' => $order->id,
            'resolution' => $resolution->value,
            'amount' => $amount,
        ];

        foreach ([$order->client, $order->designer] as $recipient) {
            if (! $recipient instanceof User) {
                continue;
            }

            try {
                $this->notifications->send(
                    user: $recipient,
                    type: NotificationType::DisputeResolved,
                    title: $title,
                    body: $body,
                    data: $data,
                    actionUrl: "/orders/{$order->id}",
                );
            } catch (Throwable $e) {
                Log::warning('DisputeResolved notification failed', [
                    'dispute_id' => $dispute->id,
                    'recipient_id' => $recipient->id,
                    'exception' => $e->getMessage(),
                ]);
            }
        }
    }

    /**
     * Audit-log under the supplied actor regardless of Auth state - service
     * methods are sometimes called from console (no Auth::id()).
     *
     * @param  array<string, mixed>  $metadata
     */
    private function logAsActor(User $actor, string $action, Dispute $dispute, array $metadata): void
    {
        \App\Models\AuditLog::create([
            'actor_id' => Auth::id() ?? $actor->id,
            'action' => $action,
            'subject_type' => $dispute->getMorphClass(),
            'subject_id' => $dispute->id,
            'metadata' => $metadata,
            'ip' => request()->ip(),
            'user_agent' => request()->userAgent(),
        ]);
    }
}
