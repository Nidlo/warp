<?php

declare(strict_types=1);

use App\Enums\ExternalPaymentStatus;
use App\Models\ExternalPayment;
use App\Models\Order;
use App\Models\Payment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function createOrderWithPrice(int $confirmedPrice = 10000): Order
{
    $client = User::factory()->create();
    $designer = User::factory()->create();

    return Order::factory()->create([
        'client_id' => $client->id,
        'designer_id' => $designer->id,
        'confirmed_price' => $confirmedPrice,
        'status' => 'confirmed',
    ]);
}

it('returns full amounts owed when no payments exist', function () {
    $order = createOrderWithPrice(10000);
    $summary = $order->payment_summary;

    expect($summary)
        ->deposit_amount->toBe(5000)
        ->balance_amount->toBe(5000)
        ->total_paid_gateway->toBe(0)
        ->total_paid_external->toBe(0)
        ->total_paid->toBe(0)
        ->amount_remaining->toBe(10000)
        ->deposit_owed->toBe(5000)
        ->balance_owed->toBe(5000)
        ->is_fully_paid->toBeFalse()
        ->deposit_status->toBeNull()
        ->balance_status->toBeNull();
});

it('shows deposit paid after successful gateway deposit', function () {
    $order = createOrderWithPrice(10000);

    Payment::factory()->deposit()->success()->create([
        'order_id' => $order->id,
        'payer_id' => $order->client_id,
        'amount' => 5000,
    ]);

    $summary = $order->refresh()->payment_summary;

    expect($summary)
        ->total_paid_gateway->toBe(5000)
        ->total_paid_external->toBe(0)
        ->total_paid->toBe(5000)
        ->amount_remaining->toBe(5000)
        ->deposit_owed->toBe(0)
        ->balance_owed->toBe(5000)
        ->is_fully_paid->toBeFalse()
        ->deposit_status->toBe('success')
        ->balance_status->toBeNull();
});

it('reduces balance owed after confirmed external payment', function () {
    $order = createOrderWithPrice(10000);

    // Pay deposit via gateway
    Payment::factory()->deposit()->success()->create([
        'order_id' => $order->id,
        'payer_id' => $order->client_id,
        'amount' => 5000,
    ]);

    // External payment of 2000 pesewas (GHS 20) confirmed
    ExternalPayment::factory()->confirmed()->create([
        'order_id' => $order->id,
        'recorded_by' => $order->client_id,
        'confirmed_by' => $order->designer_id,
        'amount' => 2000,
    ]);

    $summary = $order->refresh()->payment_summary;

    expect($summary)
        ->total_paid_gateway->toBe(5000)
        ->total_paid_external->toBe(2000)
        ->total_paid->toBe(7000)
        ->amount_remaining->toBe(3000)
        ->deposit_owed->toBe(0)
        ->balance_owed->toBe(3000)
        ->is_fully_paid->toBeFalse()
        ->deposit_status->toBe('success');
});

it('applies external payments to deposit first and overflows to balance', function () {
    $order = createOrderWithPrice(10000);
    // No gateway payments at all.

    // External payment of 7000 pesewas - exceeds deposit (5000),
    // overflow goes to balance under the Slice 4 ordering.
    ExternalPayment::factory()->confirmed()->create([
        'order_id' => $order->id,
        'recorded_by' => $order->client_id,
        'confirmed_by' => $order->designer_id,
        'amount' => 7000,
    ]);

    $summary = $order->refresh()->payment_summary;

    // 7000 external: 5000 clears deposit, 2000 overflows into balance.
    expect($summary)
        ->total_paid_external->toBe(7000)
        ->total_paid->toBe(7000)
        ->amount_remaining->toBe(3000)
        ->deposit_owed->toBe(0)
        ->balance_owed->toBe(3000)
        ->deposit_status->toBe('success')
        ->is_fully_paid->toBeFalse();
});

it('shows fully paid when mix of gateway and external covers total', function () {
    $order = createOrderWithPrice(10000);

    // Gateway deposit
    Payment::factory()->deposit()->success()->create([
        'order_id' => $order->id,
        'payer_id' => $order->client_id,
        'amount' => 5000,
    ]);

    // External covers entire balance
    ExternalPayment::factory()->confirmed()->create([
        'order_id' => $order->id,
        'recorded_by' => $order->client_id,
        'confirmed_by' => $order->designer_id,
        'amount' => 5000,
    ]);

    $summary = $order->refresh()->payment_summary;

    expect($summary)
        ->total_paid->toBe(10000)
        ->amount_remaining->toBe(0)
        ->deposit_owed->toBe(0)
        ->balance_owed->toBe(0)
        ->is_fully_paid->toBeTrue()
        ->deposit_status->toBe('success')
        ->balance_status->toBe('success');
});

it('ignores pending and rejected external payments', function () {
    $order = createOrderWithPrice(10000);

    // Pending external - should NOT count
    ExternalPayment::factory()->create([
        'order_id' => $order->id,
        'recorded_by' => $order->client_id,
        'amount' => 3000,
        'status' => ExternalPaymentStatus::Pending,
    ]);

    // Rejected external - should NOT count
    ExternalPayment::factory()->rejected()->create([
        'order_id' => $order->id,
        'recorded_by' => $order->client_id,
        'amount' => 2000,
    ]);

    $summary = $order->refresh()->payment_summary;

    expect($summary)
        ->total_paid_external->toBe(0)
        ->total_paid->toBe(0)
        ->amount_remaining->toBe(10000)
        ->deposit_owed->toBe(5000)
        ->balance_owed->toBe(5000)
        ->is_fully_paid->toBeFalse();
});
