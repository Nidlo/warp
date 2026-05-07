<?php

declare(strict_types=1);

use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentProvider;
use App\Enums\PaymentStatus;
use App\Enums\PaymentType;
use App\Models\DesignerProfile;
use App\Models\Order;
use App\Models\Payment;
use App\Models\User;
use App\Services\Payment\GatewayResponse;
use App\Services\Payment\MoolreService;
use App\Services\Payment\PaymentService;
use App\Services\Payment\PaystackService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;

/**
 * BE-H4 — Pins the partial-unique-index race closer.
 *
 * Without the index, two concurrent initiatePayment calls in the
 * same instant could both pass `expireStalePendingPayments` (no
 * stale rows yet), both pass validation, and both INSERT a pending
 * payment for the same (order, type) — leaving the user with a
 * confused UI and a double-charge risk.
 *
 * The index `payments_one_pending_per_phase` makes the second
 * INSERT fail with SQLSTATE 23505 (Postgres unique_violation), and
 * PaymentService catches it + raises a friendly ValidationException
 * the frontend can render as a banner.
 */
uses(RefreshDatabase::class);

beforeEach(function () {
    $this->moolreMock = Mockery::mock(MoolreService::class);
    $this->moolreMock->shouldReceive('provider')
        ->andReturn(PaymentProvider::Moolre)->byDefault();
    $this->moolreMock->shouldReceive('supportsMethod')
        ->andReturn(true)->byDefault();
    $this->moolreMock->shouldReceive('initializePayment')
        ->andReturn(new GatewayResponse(
            success: true,
            message: 'Payment prompt sent.',
            provider: PaymentProvider::Moolre,
            providerReference: 'moolre-tx-123',
            providerStatus: 'pending',
            data: [],
        ))->byDefault();

    $this->paystackMock = Mockery::mock(PaystackService::class);
    $this->paystackMock->shouldReceive('provider')
        ->andReturn(PaymentProvider::Paystack)->byDefault();
    $this->paystackMock->shouldReceive('supportsMethod')
        ->andReturn(true)->byDefault();

    $this->app->instance(MoolreService::class, $this->moolreMock);
    $this->app->instance(PaystackService::class, $this->paystackMock);
});

function makeOrderForConcurrentInitiate(): Order
{
    $client = User::factory()->client()->create();
    $designer = User::factory()->designer()->create();
    DesignerProfile::factory()->create([
        'user_id' => $designer->id,
        'is_accepting_orders' => true,
    ]);

    return Order::factory()->create([
        'client_id' => $client->id,
        'designer_id' => $designer->id,
        'status' => OrderStatus::Confirmed,
        'confirmed_price' => 50000,
        'budget_min' => 30000,
        'budget_max' => 50000,
    ]);
}

it('rejects a second pending payment for the same (order, type) at DB level', function () {
    // Simulates the race: first initiate already created a pending
    // record (e.g. a parallel request that landed microseconds
    // earlier). The unique partial index must reject the second.
    $order = makeOrderForConcurrentInitiate();

    Payment::create([
        'order_id' => $order->id,
        'payer_id' => $order->client_id,
        'amount' => 25000,
        'currency' => 'GHS',
        'type' => PaymentType::Deposit,
        'method' => PaymentMethod::MomoMtn,
        'status' => PaymentStatus::Pending,
        'reference' => 'STITCH-existing-1',
        'provider' => PaymentProvider::Moolre,
    ]);

    expect(fn () => Payment::create([
        'order_id' => $order->id,
        'payer_id' => $order->client_id,
        'amount' => 25000,
        'currency' => 'GHS',
        'type' => PaymentType::Deposit,
        'method' => PaymentMethod::MomoMtn,
        'status' => PaymentStatus::Pending,
        'reference' => 'STITCH-second-2',
        'provider' => PaymentProvider::Moolre,
    ]))->toThrow(\Illuminate\Database\QueryException::class);
});

it('allows multiple non-pending payments for the same (order, type)', function () {
    // The index is partial: only `pending` rows are unique. Failed +
    // success + refunded can co-exist freely (they represent the
    // historical attempts trail).
    $order = makeOrderForConcurrentInitiate();

    Payment::create([
        'order_id' => $order->id,
        'payer_id' => $order->client_id,
        'amount' => 25000,
        'currency' => 'GHS',
        'type' => PaymentType::Deposit,
        'method' => PaymentMethod::MomoMtn,
        'status' => PaymentStatus::Failed,
        'reference' => 'STITCH-failed-1',
        'provider' => PaymentProvider::Moolre,
    ]);

    Payment::create([
        'order_id' => $order->id,
        'payer_id' => $order->client_id,
        'amount' => 25000,
        'currency' => 'GHS',
        'type' => PaymentType::Deposit,
        'method' => PaymentMethod::MomoMtn,
        'status' => PaymentStatus::Failed,
        'reference' => 'STITCH-failed-2',
        'provider' => PaymentProvider::Moolre,
    ]);

    expect(Payment::count())->toBe(2);
});

it('initiate() converts the unique violation into a friendly ValidationException', function () {
    // Pre-seed a pending payment that wasn't expired by the 10-min
    // staleness sweep (created seconds ago). The next initiate hits
    // the unique index. Test pins the user-facing message so a
    // future refactor can't silently change it.
    $order = makeOrderForConcurrentInitiate();
    $client = $order->client;

    Payment::create([
        'order_id' => $order->id,
        'payer_id' => $client->id,
        'amount' => 25000,
        'currency' => 'GHS',
        'type' => PaymentType::Deposit,
        'method' => PaymentMethod::MomoMtn,
        'status' => PaymentStatus::Pending,
        'reference' => 'STITCH-existing-pending',
        'provider' => PaymentProvider::Moolre,
        'created_at' => now()->subMinutes(2), // not stale yet
    ]);

    $service = app(PaymentService::class);

    try {
        $service->initiatePayment(
            order: $order,
            payer: $client,
            type: PaymentType::Deposit,
            method: PaymentMethod::MomoMtn,
            callbackUrl: 'https://app.test/cb',
        );
        expect(true)->toBeFalse('Expected ValidationException, got none');
    } catch (ValidationException $e) {
        $messages = $e->errors();
        expect($messages)->toHaveKey('payment');
        expect($messages['payment'][0])
            ->toContain('A payment for this order is already in progress');
    }

    // No new pending record created — the existing one is still the
    // only pending row.
    expect(Payment::where('order_id', $order->id)
        ->where('status', PaymentStatus::Pending)
        ->count())->toBe(1);
});
