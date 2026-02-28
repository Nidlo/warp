<?php

declare(strict_types=1);

use App\Models\DesignerProfile;
use App\Models\Order;
use App\Models\Payment;
use App\Models\User;
use App\Enums\OrderStatus;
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
