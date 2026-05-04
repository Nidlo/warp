<?php

declare(strict_types=1);

use App\Enums\PaymentStatus;
use App\Models\Order;
use App\Models\Payment;
use App\Models\User;
use App\Services\Payment\PaymentService;
use Carbon\Carbon;

uses(Illuminate\Foundation\Testing\RefreshDatabase::class);

it('records refunded_at when handleRefundProcessed flips a payment', function () {
    Carbon::setTestNow('2026-05-03 12:00:00');

    $client = User::factory()->create();
    $designer = User::factory()->create();
    $order = Order::factory()->create([
        'client_id' => $client->id,
        'designer_id' => $designer->id,
        'confirmed_price' => 50000,
        'status' => 'confirmed',
    ]);

    $payment = Payment::factory()->deposit()->success()->create([
        'order_id' => $order->id,
        'payer_id' => $client->id,
        'amount' => 25000,
    ]);

    expect($payment->refunded_at)->toBeNull();

    /** @var PaymentService $service */
    $service = app(PaymentService::class);
    $refunded = $service->handleRefundProcessed($payment->reference, [
        'event' => 'refund.processed',
    ]);

    expect($refunded)->not->toBeNull();
    expect($refunded->status)->toBe(PaymentStatus::Refunded);
    expect($refunded->refunded_at)->not->toBeNull();
    expect($refunded->refunded_at->toDateTimeString())->toBe('2026-05-03 12:00:00');
});

it('preserves an existing refunded_at when webhook arrives after manual refund', function () {
    Carbon::setTestNow('2026-05-03 12:00:00');

    $client = User::factory()->create();
    $designer = User::factory()->create();
    $order = Order::factory()->create([
        'client_id' => $client->id,
        'designer_id' => $designer->id,
        'confirmed_price' => 50000,
        'status' => 'confirmed',
    ]);

    $earlier = Carbon::parse('2026-05-03 09:00:00');
    $payment = Payment::factory()->deposit()->create([
        'order_id' => $order->id,
        'payer_id' => $client->id,
        'amount' => 25000,
        'status' => PaymentStatus::Refunded,
        'refunded_at' => $earlier,
    ]);

    /** @var PaymentService $service */
    $service = app(PaymentService::class);
    $refunded = $service->handleRefundProcessed($payment->reference, [
        'event' => 'refund.processed',
    ]);

    // Webhook should NOT overwrite the earlier admin-issued timestamp.
    expect($refunded->refunded_at->toDateTimeString())->toBe('2026-05-03 09:00:00');
});

it('exposes refundedAt + refundReason via GraphQL on a refunded payment', function () {
    $client = User::factory()->client()->create();
    $designer = User::factory()->create();
    $order = Order::factory()->create([
        'client_id' => $client->id,
        'designer_id' => $designer->id,
        'confirmed_price' => 50000,
        'status' => 'confirmed',
    ]);
    $payment = Payment::factory()->deposit()->create([
        'order_id' => $order->id,
        'payer_id' => $client->id,
        'amount' => 25000,
        'status' => PaymentStatus::Refunded,
        'refunded_at' => Carbon::parse('2026-05-03 09:00:00'),
        'refund_reason' => 'Designer cancelled order',
    ]);

    $response = $this->actingAs($client, 'sanctum')->postJson('/graphql', [
        'query' => '
            query OrderPayments($orderId: ID!) {
                orderPayments(orderId: $orderId) {
                    id
                    status
                    refundedAt
                    refundReason
                }
            }
        ',
        'variables' => ['orderId' => $order->id],
    ]);

    $response->assertOk();
    $first = $response->json('data.orderPayments.0');
    expect($first['id'])->toBe($payment->id);
    expect($first['status'])->toBe('refunded');
    expect($first['refundReason'])->toBe('Designer cancelled order');
    expect($first['refundedAt'])->not->toBeNull();
});
