<?php

declare(strict_types=1);

use App\Enums\OrderStatus;
use App\Models\DesignerProfile;
use App\Models\Order;
use App\Models\Payment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function moolreWebhookPayload(int $txStatus, string $externalRef, array $extra = []): array
{
    $statusMap = [1 => 'Transaction Successful', 0 => 'Transaction Pending', 2 => 'Transaction Failed'];

    return [
        'status' => 1,
        'code' => 'P01',
        'message' => $statusMap[$txStatus] ?? 'Unknown',
        'data' => array_merge([
            'txstatus' => $txStatus,
            'payer' => '233241234567',
            'terminalid' => '',
            'accountnumber' => '420500413146',
            'name' => 'Test User',
            'amount' => '250.00',
            'value' => '250.00',
            'transactionid' => '32712684',
            'externalref' => $externalRef,
            'thirdpartyref' => '48149622075',
            'secret' => 'test_moolre_secret',
            'ts' => '2026-02-27 21:11:29',
        ], $extra),
        'go' => null,
    ];
}

beforeEach(function () {
    config(['moolre.webhook_secret' => 'test_moolre_secret']);
});

it('accepts valid Moolre webhook with correct secret', function () {
    $client = User::factory()->client()->create();
    $designer = User::factory()->designer()->create();
    DesignerProfile::factory()->create(['user_id' => $designer->id]);

    $order = Order::factory()->create([
        'client_id' => $client->id,
        'designer_id' => $designer->id,
        'status' => OrderStatus::Confirmed,
        'confirmed_price' => 50000,
    ]);

    $payment = Payment::factory()->deposit()->moolre()->create([
        'order_id' => $order->id,
        'payer_id' => $client->id,
        'amount' => 25000,
    ]);

    $payload = moolreWebhookPayload(1, $payment->reference);

    $response = $this->postJson('/api/webhooks/moolre', $payload);

    $response->assertOk();
    expect($response->json('status'))->toBe('ok');

    $payment->refresh();
    expect($payment->status->value)->toBe('success');
    expect($payment->paid_at)->not->toBeNull();
});

it('rejects Moolre webhook with invalid secret', function () {
    $payload = moolreWebhookPayload(1, 'STITCH-test1234-1234567890', [
        'secret' => 'wrong_secret',
    ]);

    $response = $this->postJson('/api/webhooks/moolre', $payload);

    $response->assertStatus(401);
});

it('processes failed Moolre transaction', function () {
    $client = User::factory()->client()->create();
    $designer = User::factory()->designer()->create();
    DesignerProfile::factory()->create(['user_id' => $designer->id]);

    $order = Order::factory()->create([
        'client_id' => $client->id,
        'designer_id' => $designer->id,
        'status' => OrderStatus::Confirmed,
        'confirmed_price' => 50000,
    ]);

    $payment = Payment::factory()->deposit()->moolre()->create([
        'order_id' => $order->id,
        'payer_id' => $client->id,
        'amount' => 25000,
    ]);

    $payload = moolreWebhookPayload(2, $payment->reference);

    $response = $this->postJson('/api/webhooks/moolre', $payload);

    $response->assertOk();
    $payment->refresh();
    expect($payment->status->value)->toBe('failed');
});

it('handles Moolre webhook idempotently for successful payments', function () {
    $client = User::factory()->client()->create();
    $designer = User::factory()->designer()->create();
    DesignerProfile::factory()->create(['user_id' => $designer->id]);

    $order = Order::factory()->create([
        'client_id' => $client->id,
        'designer_id' => $designer->id,
        'status' => OrderStatus::Confirmed,
        'confirmed_price' => 50000,
    ]);

    $payment = Payment::factory()->deposit()->success()->moolre()->create([
        'order_id' => $order->id,
        'payer_id' => $client->id,
        'amount' => 25000,
    ]);

    $payload = moolreWebhookPayload(1, $payment->reference);

    $response = $this->postJson('/api/webhooks/moolre', $payload);

    $response->assertOk();
    $payment->refresh();
    expect($payment->status->value)->toBe('success');
});

it('handles unknown reference in Moolre webhook gracefully', function () {
    $payload = moolreWebhookPayload(1, 'STITCH-nonexist-99999');

    $response = $this->postJson('/api/webhooks/moolre', $payload);

    $response->assertOk();
});

it('keeps payment pending on txstatus=0 (no-op, BE-PAY-17)', function () {
    // Moolre fires txstatus=0 to mean "still pending" - this should NOT
    // flip the payment to success or failed; just log and ack 200.
    $client = User::factory()->client()->create();
    $designer = User::factory()->designer()->create();
    DesignerProfile::factory()->create(['user_id' => $designer->id]);
    $order = Order::factory()->create([
        'client_id' => $client->id,
        'designer_id' => $designer->id,
        'status' => OrderStatus::Confirmed,
        'confirmed_price' => 50000,
    ]);
    $payment = Payment::factory()->deposit()->moolre()->create([
        'order_id' => $order->id,
        'payer_id' => $client->id,
        'amount' => 25000,
    ]);
    expect($payment->status->value)->toBe('pending');

    $payload = moolreWebhookPayload(0, $payment->reference);
    $response = $this->postJson('/api/webhooks/moolre', $payload);

    $response->assertOk();
    $payment->refresh();
    expect($payment->status->value)->toBe('pending');
});

it('acks unhandled txstatus values without throwing (BE-PAY-17)', function () {
    // Anything outside {0,1,2} hits the `default` arm in the match - log
    // and return 200 so Moolre doesn't keep retrying. Exercising txstatus=99
    // as a stand-in for any future / unknown status code.
    $client = User::factory()->client()->create();
    $designer = User::factory()->designer()->create();
    DesignerProfile::factory()->create(['user_id' => $designer->id]);
    $order = Order::factory()->create([
        'client_id' => $client->id,
        'designer_id' => $designer->id,
        'status' => OrderStatus::Confirmed,
        'confirmed_price' => 50000,
    ]);
    $payment = Payment::factory()->deposit()->moolre()->create([
        'order_id' => $order->id,
        'payer_id' => $client->id,
        'amount' => 25000,
    ]);

    $payload = moolreWebhookPayload(99, $payment->reference);
    $response = $this->postJson('/api/webhooks/moolre', $payload);

    $response->assertOk();
    expect($response->json('status'))->toBe('ok');
    // Payment unchanged - no transition fired.
    expect($payment->fresh()->status->value)->toBe('pending');
});

it('handles Moolre webhook idempotently when a failed event replays (BE-H1)', function () {
    // Same provider event_id arriving twice on a payment that's already
    // Failed must NOT re-fire failure side-effects (PaymentStatusChanged
    // dispatches, refund attempts, etc.). The event_id is recorded on
    // the first delivery and short-circuited on the second.
    $client = User::factory()->client()->create();
    $designer = User::factory()->designer()->create();
    DesignerProfile::factory()->create(['user_id' => $designer->id]);
    $order = Order::factory()->create([
        'client_id' => $client->id,
        'designer_id' => $designer->id,
        'status' => OrderStatus::Confirmed,
        'confirmed_price' => 50000,
    ]);
    $payment = Payment::factory()->deposit()->moolre()->create([
        'order_id' => $order->id,
        'payer_id' => $client->id,
        'amount' => 25000,
    ]);

    $payload = moolreWebhookPayload(2, $payment->reference, ['transactionid' => 'mlr-fail-evt-1']);

    $first = $this->postJson('/api/webhooks/moolre', $payload);
    $first->assertOk();

    $payment->refresh();
    expect($payment->status->value)->toBe('failed');
    $appliedAfterFirst = $payment->metadata['applied_event_ids'] ?? [];

    $second = $this->postJson('/api/webhooks/moolre', $payload);
    $second->assertOk();

    $payment->refresh();
    expect($payment->status->value)->toBe('failed')
        ->and($payment->metadata['applied_event_ids'] ?? [])->toEqual($appliedAfterFirst);
});

it('rejects an out-of-order success after the payment is already failed (BE-H1)', function () {
    // canTransition only permits Pending→Success, Pending→Failed,
    // Success→Refunded. A success arriving for a Failed payment without
    // the locally-expired marker is suspicious (gateway out-of-order
    // delivery, or a misrouted webhook) - log + ack 200, do not flip.
    $client = User::factory()->client()->create();
    $designer = User::factory()->designer()->create();
    DesignerProfile::factory()->create(['user_id' => $designer->id]);
    $order = Order::factory()->create([
        'client_id' => $client->id,
        'designer_id' => $designer->id,
        'status' => OrderStatus::Confirmed,
        'confirmed_price' => 50000,
    ]);
    $payment = Payment::factory()->deposit()->failed()->moolre()->create([
        'order_id' => $order->id,
        'payer_id' => $client->id,
        'amount' => 25000,
        'provider_status' => 'declined', // gateway-reported failure, not local expiry
    ]);

    $response = $this->postJson(
        '/api/webhooks/moolre',
        moolreWebhookPayload(1, $payment->reference, ['transactionid' => 'mlr-late-ok']),
    );

    $response->assertOk();
    $payment->refresh();

    expect($payment->status->value)->toBe('failed')
        ->and($payment->paid_at)->toBeNull();
});

it('rejects an out-of-order failed after the payment is already success (BE-H1)', function () {
    // The audit's H1 specifically called out: a charge.failed arriving
    // after charge.success would otherwise re-mark Success as Failed
    // because isFailed() is false at that point. canTransition blocks
    // Success→Failed entirely.
    $client = User::factory()->client()->create();
    $designer = User::factory()->designer()->create();
    DesignerProfile::factory()->create(['user_id' => $designer->id]);
    $order = Order::factory()->create([
        'client_id' => $client->id,
        'designer_id' => $designer->id,
        'status' => OrderStatus::Confirmed,
        'confirmed_price' => 50000,
    ]);
    $payment = Payment::factory()->deposit()->success()->moolre()->create([
        'order_id' => $order->id,
        'payer_id' => $client->id,
        'amount' => 25000,
    ]);

    $response = $this->postJson(
        '/api/webhooks/moolre',
        moolreWebhookPayload(2, $payment->reference, ['transactionid' => 'mlr-late-fail']),
    );

    $response->assertOk();
    $payment->refresh();

    expect($payment->status->value)->toBe('success');
});

it('rejects Moolre webhook with non-JSON content type (BE-H14)', function () {
    // Replay attack with form-encoded body - Moolre's secret-field check might
    // pass on a misencoded payload, but the request never reaches the verifier.
    $payload = moolreWebhookPayload(1, 'STITCH-anything');

    $response = $this->call(
        'POST',
        '/api/webhooks/moolre',
        $payload,                              // Laravel encodes as form params
        [],
        [],
        ['CONTENT_TYPE' => 'application/x-www-form-urlencoded'],
    );

    $response->assertStatus(400);
    expect($response->json('error'))->toContain('application/json');
});
