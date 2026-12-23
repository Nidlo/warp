<?php

declare(strict_types=1);

use App\Enums\DisputeResolution;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Enums\PaymentType;
use App\Enums\PayoutStatus;
use App\Models\DesignerProfile;
use App\Models\Dispute;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Payout;
use App\Models\User;
use App\Services\Dispute\DisputeService;
use App\Services\Order\OrderService;
use App\Services\Payment\PaymentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->client = User::factory()->client()->create();
    $this->designer = User::factory()->designer()->create();
    DesignerProfile::factory()->create(['user_id' => $this->designer->id]);
});

function orderAt(OrderStatus $status, User $client, User $designer): Order
{
    return Order::factory()->create([
        'client_id' => $client->id,
        'designer_id' => $designer->id,
        'status' => $status,
        'confirmed_price' => 100_000,
    ]);
}

function paidPayment(Order $order, PaymentType $type, int $amount): Payment
{
    return Payment::factory()->success()->create([
        'order_id' => $order->id,
        'payer_id' => $order->client_id,
        'type' => $type,
        'amount' => $amount,
        'total_charged_pesewas' => $amount,
        'paid_at' => now(),
    ]);
}

/**
 * Stands in for the gateway: every refund is confirmed for the amount
 * asked, and the requested amounts are recorded for assertions.
 */
function confirmingRefunds(array &$requested): void
{
    $mock = Mockery::mock(PaymentService::class);
    $mock->shouldReceive('initiateRefund')->andReturnUsing(function (Payment $p, ?int $amount = null) use (&$requested): Payment {
        $requested[] = $amount;
        $p->forceFill([
            'status' => PaymentStatus::Refunded->value,
            'metadata' => ['refunded_amount_pesewas' => $amount ?? $p->refundableAmount()],
        ])->save();

        return $p;
    });
    app()->instance(PaymentService::class, $mock);
}

it('lets the designer move an order only through production steps', function (OrderStatus $target) {
    $order = orderAt(OrderStatus::Pending, $this->client, $this->designer);

    expect(fn () => app(OrderService::class)->updateOrderStatus($order, $this->designer, $target))
        ->toThrow(ValidationException::class, 'Use the order actions');

    expect($order->fresh()->status)->toBe(OrderStatus::Pending);
})->with([
    'confirm without a price' => OrderStatus::Confirmed,
    'cancel without refunds' => OrderStatus::Cancelled,
    'decline' => OrderStatus::Declined,
]);

it('does not let the designer mark an order delivered or paused directly', function (OrderStatus $from, OrderStatus $target) {
    $order = orderAt($from, $this->client, $this->designer);

    expect(fn () => app(OrderService::class)->updateOrderStatus($order, $this->designer, $target))
        ->toThrow(ValidationException::class);
})->with([
    'deliver' => [OrderStatus::Ready, OrderStatus::Delivered],
    'pause' => [OrderStatus::Confirmed, OrderStatus::Paused],
]);

it('still lets the designer advance production', function () {
    $order = orderAt(OrderStatus::Cutting, $this->client, $this->designer);

    $updated = app(OrderService::class)->updateOrderStatus($order, $this->designer, OrderStatus::Sewing);

    expect($updated->status)->toBe(OrderStatus::Sewing);
});

it('refunds everything paid when the client cancels before cutting', function () {
    $requested = [];
    confirmingRefunds($requested);
    $order = orderAt(OrderStatus::FabricReady, $this->client, $this->designer);
    $deposit = paidPayment($order, PaymentType::Deposit, 50_000);
    $balance = paidPayment($order, PaymentType::Balance, 50_000);

    app(OrderService::class)->cancelOrder($order, $this->client, 'Changed my mind');

    expect($order->fresh()->status)->toBe(OrderStatus::Cancelled)
        ->and($deposit->fresh()->status)->toBe(PaymentStatus::Refunded)
        ->and($balance->fresh()->status)->toBe(PaymentStatus::Refunded)
        ->and($requested)->toBe([null, null]);
});

it('stops the client cancelling once cutting has started', function () {
    $order = orderAt(OrderStatus::Cutting, $this->client, $this->designer);

    expect(fn () => app(OrderService::class)->cancelOrder($order, $this->client))
        ->toThrow(ValidationException::class, 'Cutting has started');

    expect($order->fresh()->status)->toBe(OrderStatus::Cutting);
});

it('refunds everything and claws back the payout when the designer cancels mid-production', function () {
    $requested = [];
    confirmingRefunds($requested);
    $order = orderAt(OrderStatus::Sewing, $this->client, $this->designer);
    $deposit = paidPayment($order, PaymentType::Deposit, 50_000);
    $payout = Payout::factory()->success()->create([
        'payment_id' => $deposit->id,
        'order_id' => $order->id,
        'designer_id' => $this->designer->id,
        'net_amount' => 45_000,
    ]);

    app(OrderService::class)->cancelOrder($order, $this->designer, 'Cannot source the fabric');

    expect($deposit->fresh()->status)->toBe(PaymentStatus::Refunded)
        ->and($this->designer->fresh()->balanceInt)->toBe(-45_000)
        ->and($payout->fresh()->metadata['clawback_pesewas'])->toBe(45_000);
});

it('refunds only the chosen amount on a partial dispute refund and claws back in proportion', function () {
    $requested = [];
    confirmingRefunds($requested);
    $order = orderAt(OrderStatus::Delivered, $this->client, $this->designer);
    $payment = paidPayment($order, PaymentType::Deposit, 100_000);
    Payout::factory()->success()->create([
        'payment_id' => $payment->id,
        'order_id' => $order->id,
        'designer_id' => $this->designer->id,
        'net_amount' => 90_000,
    ]);
    $admin = User::factory()->create();
    $dispute = Dispute::factory()->investigating()->create(['order_id' => $order->id, 'opened_by' => $this->client->id]);

    app(DisputeService::class)->resolve($dispute, $admin, DisputeResolution::PartialRefund, 25_000, 'Hem was wrong; quarter refunded.');

    expect($requested)->toBe([25_000])
        ->and($this->designer->fresh()->balanceInt)->toBe(-22_500);
});

it('runs the clawback only once when the refund is retried', function () {
    $requested = [];
    confirmingRefunds($requested);
    $order = orderAt(OrderStatus::Confirmed, $this->client, $this->designer);
    $deposit = paidPayment($order, PaymentType::Deposit, 50_000);
    Payout::factory()->success()->create([
        'payment_id' => $deposit->id,
        'order_id' => $order->id,
        'designer_id' => $this->designer->id,
        'net_amount' => 45_000,
    ]);

    $service = app(App\Services\Order\OrderRefundClawbackService::class);
    $service->execute($order, 'first run');
    $service->execute($order, 'second run');

    expect($this->designer->fresh()->balanceInt)->toBe(-45_000);
});

it('keeps a payout in the wallet when only part of it is refunded', function () {
    $requested = [];
    confirmingRefunds($requested);
    $order = orderAt(OrderStatus::Delivered, $this->client, $this->designer);
    $payment = paidPayment($order, PaymentType::Deposit, 100_000);
    $payout = Payout::factory()->create([
        'payment_id' => $payment->id,
        'order_id' => $order->id,
        'designer_id' => $this->designer->id,
        'net_amount' => 90_000,
        'status' => PayoutStatus::WalletPending,
    ]);

    app(App\Services\Order\OrderRefundClawbackService::class)->execute($order, 'partial', 10_000);

    expect($payout->fresh()->status)->toBe(PayoutStatus::WalletPending)
        ->and($this->designer->fresh()->balanceInt)->toBe(0);
});
