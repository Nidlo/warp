<?php

declare(strict_types=1);

namespace App\Services\Order;

use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Enums\PaymentType;
use App\Models\Order;
use App\Models\User;
use App\Services\Media\ImageKitService;
use App\Services\Payment\PaymentService;
use GraphQL\Error\Error;
use Illuminate\Http\UploadedFile;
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
     * Allowed state transitions for the order lifecycle.
     *
     * @var array<string, OrderStatus[]>
     */
    private const ALLOWED_TRANSITIONS = [
        'pending' => [OrderStatus::Confirmed, OrderStatus::Declined, OrderStatus::Cancelled],
        'confirmed' => [OrderStatus::FabricReady, OrderStatus::Cancelled],
        'fabric_ready' => [OrderStatus::Cutting, OrderStatus::Cancelled],
        'cutting' => [OrderStatus::Sewing, OrderStatus::Cancelled],
        'sewing' => [OrderStatus::Finishing, OrderStatus::Cancelled],
        'finishing' => [OrderStatus::Ready, OrderStatus::Cancelled],
        'ready' => [OrderStatus::Delivered, OrderStatus::Cancelled],
    ];

    public function __construct(
        private readonly ImageKitService $imageKit,
        private readonly OrderNotificationService $notifications,
        private readonly PaymentService $paymentService,
    ) {}

    public function canTransition(OrderStatus $from, OrderStatus $to): bool
    {
        $allowed = self::ALLOWED_TRANSITIONS[$from->value] ?? [];

        return in_array($to, $allowed, true);
    }

    /**
     * Transition an order to a new status and record the update.
     *
     * @throws ValidationException
     */
    public function transition(
        Order $order,
        OrderStatus $to,
        User $actor,
        ?string $notes = null,
        ?array $photos = null,
        bool $acceptUnpaidDeposit = false,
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
        if ($from === OrderStatus::Confirmed && $to === OrderStatus::FabricReady) {
            $depositPaid = $order->payments()
                ->where('type', PaymentType::Deposit)
                ->where('status', PaymentStatus::Success)
                ->exists();

            if (! $depositPaid && ! $acceptUnpaidDeposit) {
                throw new Error(
                    message: 'Deposit has not been recorded for this order. Confirm to continue anyway.',
                    extensions: ['code' => 'DEPOSIT_NOT_PAID'],
                );
            }

            $proceededWithoutDeposit = ! $depositPaid;
        }

        $order = DB::transaction(function () use ($order, $from, $to, $actor, $notes, $photos, $proceededWithoutDeposit) {
            $updates = ['status' => $to];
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
                'updated_by' => $actor->id,
                'proceeded_without_deposit' => $proceededWithoutDeposit,
            ]);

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
     * Designer responds to a pending order: accept, counter, or decline.
     *
     * @throws ValidationException
     */
    public function respondToOrder(
        Order $order,
        User $designer,
        string $action,
        ?int $counterPrice = null,
        ?string $counterMessage = null,
        ?string $declineReason = null,
    ): Order {
        $this->assertDesigner($order, $designer);
        $this->assertStatus($order, OrderStatus::Pending);

        return match ($action) {
            'accept' => $this->acceptOrder($order, $designer),
            'counter' => $this->counterOrder($order, $designer, $counterPrice, $counterMessage),
            'decline' => $this->declineOrder($order, $designer, $declineReason),
            default => throw ValidationException::withMessages([
                'action' => ["Invalid action '{$action}'. Must be accept, counter, or decline."],
            ]),
        };
    }

    /**
     * Client confirms a counter-offered order.
     *
     * @throws ValidationException
     */
    public function confirmOrder(Order $order, User $client): Order
    {
        $this->assertClient($order, $client);
        $this->assertStatus($order, OrderStatus::Pending);

        if ($order->counter_price === null) {
            throw ValidationException::withMessages([
                'order' => ['No counter offer to confirm.'],
            ]);
        }

        return DB::transaction(function () use ($order, $client) {
            $order->update([
                'confirmed_price' => $order->counter_price,
            ]);

            return $this->transition($order, OrderStatus::Confirmed, $client, 'Client accepted counter offer.');
        });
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
    ): Order {
        $this->assertDesigner($order, $designer);

        $photos = null;
        if ($photoFiles) {
            $photos = array_map(
                fn (UploadedFile $file) => $this->imageKit->upload($file, 'order-updates')['url'],
                $photoFiles,
            );
        }

        return $this->transition($order, $newStatus, $designer, $notes, $photos, $acceptUnpaidDeposit);
    }

    /**
     * Cancel an order. Client can cancel before confirmed; designer can cancel anytime before delivered.
     *
     * @throws ValidationException
     */
    public function cancelOrder(Order $order, User $actor, ?string $reason = null): Order
    {
        $this->assertParticipant($order, $actor);

        $isClient = $order->client_id !== null && $order->client_id === $actor->id;
        $isDesigner = $order->designer_id === $actor->id;

        if ($isClient && ! in_array($order->status, [OrderStatus::Pending, OrderStatus::Confirmed], true)) {
            throw ValidationException::withMessages([
                'order' => ['Clients can only cancel orders that are pending or confirmed.'],
            ]);
        }

        if ($isDesigner && in_array($order->status, [OrderStatus::Delivered, OrderStatus::Cancelled, OrderStatus::Declined], true)) {
            throw ValidationException::withMessages([
                'order' => ['Cannot cancel an order that is already delivered, cancelled, or declined.'],
            ]);
        }

        $previousStatus = $order->status;

        $order = DB::transaction(function () use ($order, $actor, $reason) {
            $order->update([
                'cancelled_at' => now(),
                'cancelled_by' => $actor->id,
                'cancel_reason' => $reason,
            ]);

            return $this->transition($order, OrderStatus::Cancelled, $actor, $reason);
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

        // Auto-refund deposit if cancelled before cutting stage
        if (in_array($previousStatus, [OrderStatus::Confirmed, OrderStatus::FabricReady], true)) {
            $depositPayment = $order->payments()
                ->where('type', PaymentType::Deposit)
                ->where('status', PaymentStatus::Success)
                ->first();

            if ($depositPayment) {
                try {
                    $this->paymentService->initiateRefund($depositPayment);
                } catch (\Throwable $e) {
                    Log::error('Auto-refund failed on order cancellation', [
                        'order_id' => $order->id,
                        'payment_id' => $depositPayment->id,
                        'error' => $e->getMessage(),
                    ]);
                }
            }
        }

        return $order;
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
    private function acceptOrder(Order $order, User $designer): Order
    {
        return DB::transaction(function () use ($order, $designer) {
            $order->update([
                'confirmed_price' => $order->budget_max,
            ]);

            return $this->transition($order, OrderStatus::Confirmed, $designer, 'Designer accepted the order.');
        });
    }

    /**
     * @throws ValidationException
     */
    private function counterOrder(Order $order, User $designer, ?int $counterPrice, ?string $counterMessage): Order
    {
        if ($counterPrice === null || $counterPrice <= 0) {
            throw ValidationException::withMessages([
                'counterPrice' => ['A valid counter price is required.'],
            ]);
        }

        $order->update([
            'counter_price' => $counterPrice,
            'counter_message' => $counterMessage,
        ]);

        $order->updates()->create([
            'from_status' => OrderStatus::Pending,
            'to_status' => OrderStatus::Pending,
            'notes' => $counterMessage ?? 'Designer sent a counter offer.',
            'updated_by' => $designer->id,
        ]);

        return $order->refresh();
    }

    /**
     * @throws ValidationException
     */
    private function declineOrder(Order $order, User $designer, ?string $reason): Order
    {
        $order->update(['decline_reason' => $reason]);

        return $this->transition($order, OrderStatus::Declined, $designer, $reason ?? 'Designer declined the order.');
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
