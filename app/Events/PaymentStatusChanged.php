<?php

declare(strict_types=1);

namespace App\Events;

use App\Models\Payment;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class PaymentStatusChanged implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public function __construct(
        public readonly Payment $payment,
    ) {}

    /**
     * @return array<PrivateChannel>
     */
    public function broadcastOn(): array
    {
        return [
            new PrivateChannel('order.'.$this->payment->order_id),
        ];
    }

    public function broadcastAs(): string
    {
        return 'payment.status.changed';
    }

    /**
     * @return array<string, mixed>
     */
    public function broadcastWith(): array
    {
        return [
            'paymentId' => $this->payment->id,
            'orderId' => $this->payment->order_id,
            'reference' => $this->payment->reference,
            'type' => $this->payment->type->value,
            'status' => $this->payment->status->value,
            'amount' => $this->payment->amount,
            'paidAt' => $this->payment->paid_at?->toISOString(),
        ];
    }
}
