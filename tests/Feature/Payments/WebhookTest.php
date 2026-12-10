<?php

declare(strict_types=1);

use App\Enums\OrderStatus;
use App\Models\DesignerProfile;
use App\Models\Order;
use App\Models\Payment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function webhookPayload(string $event, string $reference, array $extra = []): array
{
    return array_merge([
        'event' => $event,
        'data' => array_merge([
            'reference' => $reference,
            'status' => match ($event) {
                'charge.success' => 'success',
                'charge.failed' => 'failed',
                'refund.processed' => 'processed',
                default => 'unknown',
            },
            'gateway_response' => 'Successful',
            'channel' => 'mobile_money',
        ], $extra),
    ]);
}

function webhookSignature(array $payload): string
{
    return hash_hmac('sha512', json_encode($payload), config('paystack.webhook_secret'));
}

beforeEach(function () {
    config(['paystack.webhook_secret' => 'test_webhook_secret']);
});

it('accepts valid webhook signature', function () {
    $client = User::factory()->client()->create();
    $designer = User::factory()->designer()->create();
    DesignerProfile::factory()->create(['user_id' => $designer->id]);

    $order = Order::factory()->create([
        'client_id' => $client->id,
        'designer_id' => $designer->id,
        'status' => OrderStatus::Confirmed,
        'confirmed_price' => 50000,
    ]);

    $payment = Payment::factory()->deposit()->create([
        'order_id' => $order->id,
        'payer_id' => $client->id,
        'amount' => 25000,
    ]);

    $payload = webhookPayload('charge.success', $payment->reference);
    $signature = webhookSignature($payload);

    $response = $this->postJson('/api/webhooks/paystack', $payload, [
        'X-Paystack-Signature' => $signature,
    ]);

    $response->assertOk();
    expect($response->json('status'))->toBe('ok');

    $payment->refresh();
    expect($payment->status->value)->toBe('success');
    expect($payment->paid_at)->not->toBeNull();
});

it('rejects invalid webhook signature', function () {
    $payload = webhookPayload('charge.success', 'fake-ref');

    $response = $this->postJson('/api/webhooks/paystack', $payload, [
        'X-Paystack-Signature' => 'invalid_signature',
    ]);

    $response->assertStatus(401);
});

it('processes charge.success webhook idempotently', function () {
    $client = User::factory()->client()->create();
    $designer = User::factory()->designer()->create();
    DesignerProfile::factory()->create(['user_id' => $designer->id]);

    $order = Order::factory()->create([
        'client_id' => $client->id,
        'designer_id' => $designer->id,
        'status' => OrderStatus::Confirmed,
        'confirmed_price' => 50000,
    ]);

    $payment = Payment::factory()->deposit()->success()->create([
        'order_id' => $order->id,
        'payer_id' => $client->id,
        'amount' => 25000,
    ]);

    $payload = webhookPayload('charge.success', $payment->reference);
    $signature = webhookSignature($payload);

    // Processing a success webhook for already-successful payment should be idempotent
    $response = $this->postJson('/api/webhooks/paystack', $payload, [
        'X-Paystack-Signature' => $signature,
    ]);

    $response->assertOk();
    $payment->refresh();
    expect($payment->status->value)->toBe('success');
});

it('processes charge.failed webhook', function () {
    $client = User::factory()->client()->create();
    $designer = User::factory()->designer()->create();
    DesignerProfile::factory()->create(['user_id' => $designer->id]);

    $order = Order::factory()->create([
        'client_id' => $client->id,
        'designer_id' => $designer->id,
        'status' => OrderStatus::Confirmed,
        'confirmed_price' => 50000,
    ]);

    $payment = Payment::factory()->deposit()->create([
        'order_id' => $order->id,
        'payer_id' => $client->id,
        'amount' => 25000,
    ]);

    $payload = webhookPayload('charge.failed', $payment->reference, [
        'gateway_response' => 'Insufficient Funds',
    ]);
    $signature = webhookSignature($payload);

    $response = $this->postJson('/api/webhooks/paystack', $payload, [
        'X-Paystack-Signature' => $signature,
    ]);

    $response->assertOk();
    $payment->refresh();
    expect($payment->status->value)->toBe('failed');
});

it('returns 400 for missing reference', function () {
    $payload = ['event' => 'charge.success', 'data' => []];
    $signature = webhookSignature($payload);

    $response = $this->postJson('/api/webhooks/paystack', $payload, [
        'X-Paystack-Signature' => $signature,
    ]);

    $response->assertStatus(400);
});

it('handles unknown reference gracefully', function () {
    $payload = webhookPayload('charge.success', 'STITCH-nonexist-99999');
    $signature = webhookSignature($payload);

    $response = $this->postJson('/api/webhooks/paystack', $payload, [
        'X-Paystack-Signature' => $signature,
    ]);

    // Should still return 200 to prevent Paystack retries
    $response->assertOk();
});

// ─── Status-machine + event-id idempotency (BE-H1) ──────────────────────────

it('rejects an out-of-order failed event after success', function () {
    // Audit BE-H1: Paystack/Moolre can re-deliver out of order. A stale
    // charge.failed arriving after charge.success used to flip the
    // payment back to failed because isFailed() was false at that point.
    $client = User::factory()->client()->create();
    $designer = User::factory()->designer()->create();
    DesignerProfile::factory()->create(['user_id' => $designer->id]);

    $order = Order::factory()->create([
        'client_id' => $client->id,
        'designer_id' => $designer->id,
        'status' => OrderStatus::Confirmed,
        'confirmed_price' => 50000,
    ]);

    $payment = Payment::factory()->deposit()->success()->create([
        'order_id' => $order->id,
        'payer_id' => $client->id,
        'amount' => 25000,
    ]);

    $payload = webhookPayload('charge.failed', $payment->reference, [
        'id' => 'paystack_evt_late_failure',
        'gateway_response' => 'Insufficient Funds',
    ]);
    $signature = webhookSignature($payload);

    $response = $this->postJson('/api/webhooks/paystack', $payload, [
        'X-Paystack-Signature' => $signature,
    ]);

    $response->assertOk();
    $payment->refresh();
    // Status stays success - the late failed event is rejected.
    expect($payment->status->value)->toBe('success');
});

it('short-circuits a replayed event_id without duplicating side-effects', function () {
    $client = User::factory()->client()->create();
    $designer = User::factory()->designer()->create();
    DesignerProfile::factory()->create(['user_id' => $designer->id]);

    $order = Order::factory()->create([
        'client_id' => $client->id,
        'designer_id' => $designer->id,
        'status' => OrderStatus::Confirmed,
        'confirmed_price' => 50000,
    ]);

    $payment = Payment::factory()->deposit()->create([
        'order_id' => $order->id,
        'payer_id' => $client->id,
        'amount' => 25000,
    ]);

    $payload = webhookPayload('charge.success', $payment->reference, [
        'id' => 'paystack_evt_abc123',
    ]);
    $signature = webhookSignature($payload);

    // First delivery.
    $this->postJson('/api/webhooks/paystack', $payload, [
        'X-Paystack-Signature' => $signature,
    ])->assertOk();

    // Second delivery of the SAME event_id (Paystack retry).
    $this->postJson('/api/webhooks/paystack', $payload, [
        'X-Paystack-Signature' => $signature,
    ])->assertOk();

    $payment->refresh();
    expect($payment->status->value)->toBe('success');
    // event_id recorded so the next replay is short-circuited cheaply.
    expect($payment->metadata['applied_event_ids'] ?? [])
        ->toContain('paystack_evt_abc123');
});

it('records the event_id when a fresh success transition lands', function () {
    $client = User::factory()->client()->create();
    $designer = User::factory()->designer()->create();
    DesignerProfile::factory()->create(['user_id' => $designer->id]);

    $order = Order::factory()->create([
        'client_id' => $client->id,
        'designer_id' => $designer->id,
        'status' => OrderStatus::Confirmed,
        'confirmed_price' => 50000,
    ]);

    $payment = Payment::factory()->deposit()->create([
        'order_id' => $order->id,
        'payer_id' => $client->id,
        'amount' => 25000,
    ]);

    $payload = webhookPayload('charge.success', $payment->reference, [
        'id' => 'paystack_evt_fresh',
    ]);
    $signature = webhookSignature($payload);

    $this->postJson('/api/webhooks/paystack', $payload, [
        'X-Paystack-Signature' => $signature,
    ])->assertOk();

    $payment->refresh();
    expect($payment->metadata['applied_event_ids'] ?? [])
        ->toContain('paystack_evt_fresh');
});

it('rejects Paystack webhook with non-JSON content type (BE-H14)', function () {
    $payload = webhookPayload('charge.success', 'STITCH-anything');
    $signature = webhookSignature($payload);

    $response = $this->call(
        'POST',
        '/api/webhooks/paystack',
        $payload,                              // form-encoded
        [],
        [],
        [
            'CONTENT_TYPE' => 'application/x-www-form-urlencoded',
            'HTTP_X_PAYSTACK_SIGNATURE' => $signature,
        ],
    );

    $response->assertStatus(400);
    expect($response->json('error'))->toContain('application/json');
});
