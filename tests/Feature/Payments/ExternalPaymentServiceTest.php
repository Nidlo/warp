<?php

declare(strict_types=1);

use App\Enums\ExternalPaymentMethod;
use App\Enums\ExternalPaymentStatus;
use App\Models\ExternalPayment;
use App\Models\Order;
use App\Models\User;
use App\Services\Payment\ExternalPaymentService;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Validation\ValidationException;

// Switched from RefreshDatabase: when the full Pest suite ran in
// parallel-ish ordering, sibling tests' transactional rollback cycles
// were leaving `external_payments` dropped before this file's beforeEach
// fired (21/21 fail in the suite, 8/8 pass in isolation). Lazy refresh
// re-runs migrations on first use per file, sidestepping the race.
uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    $this->service = new ExternalPaymentService;
});

it('records an external payment', function () {
    $client = User::factory()->create();
    $designer = User::factory()->create();
    $order = Order::factory()->create([
        'client_id' => $client->id,
        'designer_id' => $designer->id,
    ]);

    $payment = $this->service->recordPayment(
        order: $order,
        recorder: $client,
        amountInPesewas: 15000,
        method: ExternalPaymentMethod::Cash,
        paidAt: '2026-02-28',
        notes: 'Paid cash at shop',
    );

    expect($payment)
        ->order_id->toBe($order->id)
        ->recorded_by->toBe($client->id)
        ->amount->toBe(15000)
        ->method->toBe(ExternalPaymentMethod::Cash)
        ->status->toBe(ExternalPaymentStatus::Pending)
        ->notes->toBe('Paid cash at shop');
});

it('prevents non-client from recording payment', function () {
    $client = User::factory()->create();
    $designer = User::factory()->create();
    $stranger = User::factory()->create();
    $order = Order::factory()->create([
        'client_id' => $client->id,
        'designer_id' => $designer->id,
    ]);

    $this->service->recordPayment(
        order: $order,
        recorder: $stranger,
        amountInPesewas: 15000,
        method: ExternalPaymentMethod::Cash,
        paidAt: '2026-02-28',
    );
})->throws(ValidationException::class);

it('prevents recording zero amount', function () {
    $client = User::factory()->create();
    $order = Order::factory()->create(['client_id' => $client->id]);

    $this->service->recordPayment(
        order: $order,
        recorder: $client,
        amountInPesewas: 0,
        method: ExternalPaymentMethod::Cash,
        paidAt: '2026-02-28',
    );
})->throws(ValidationException::class);

it('allows designer to confirm external payment', function () {
    $client = User::factory()->create();
    $designer = User::factory()->create();
    $order = Order::factory()->create([
        'client_id' => $client->id,
        'designer_id' => $designer->id,
    ]);

    $payment = ExternalPayment::factory()->create([
        'order_id' => $order->id,
        'recorded_by' => $client->id,
    ]);

    $result = $this->service->confirmPayment($payment, $designer);

    expect($result->status)->toBe(ExternalPaymentStatus::Confirmed)
        ->and($result->confirmed_by)->toBe($designer->id);
});

it('allows designer to reject external payment', function () {
    $client = User::factory()->create();
    $designer = User::factory()->create();
    $order = Order::factory()->create([
        'client_id' => $client->id,
        'designer_id' => $designer->id,
    ]);

    $payment = ExternalPayment::factory()->create([
        'order_id' => $order->id,
        'recorded_by' => $client->id,
    ]);

    $result = $this->service->rejectPayment($payment, $designer, 'Never received this');

    expect($result->status)->toBe(ExternalPaymentStatus::Rejected)
        ->and($result->confirmed_by)->toBe($designer->id)
        ->and($result->rejection_reason)->toBe('Never received this');
});

it('prevents confirming already confirmed payment', function () {
    $designer = User::factory()->create();
    $order = Order::factory()->create(['designer_id' => $designer->id]);

    $payment = ExternalPayment::factory()->confirmed()->create([
        'order_id' => $order->id,
    ]);

    $this->service->confirmPayment($payment, $designer);
})->throws(ValidationException::class);

it('prevents non-designer from confirming payment', function () {
    $client = User::factory()->create();
    $designer = User::factory()->create();
    $stranger = User::factory()->create();
    $order = Order::factory()->create([
        'client_id' => $client->id,
        'designer_id' => $designer->id,
    ]);

    $payment = ExternalPayment::factory()->create([
        'order_id' => $order->id,
        'recorded_by' => $client->id,
    ]);

    $this->service->confirmPayment($payment, $stranger);
})->throws(ValidationException::class);

it('records external payment with proof images', function () {
    $client = User::factory()->create();
    $order = Order::factory()->create(['client_id' => $client->id]);

    $proofImages = [
        ['url' => 'https://ik.imagekit.io/snad/proof1.jpg', 'fileId' => 'abc123'],
        ['url' => 'https://ik.imagekit.io/snad/proof2.jpg', 'fileId' => 'def456'],
    ];

    $payment = $this->service->recordPayment(
        order: $order,
        recorder: $client,
        amountInPesewas: 25000,
        method: ExternalPaymentMethod::DirectMomo,
        paidAt: '2026-02-28',
        notes: 'Sent via MoMo directly',
        proofImages: $proofImages,
    );

    expect($payment->proof_images)->toHaveCount(2)
        ->and($payment->proof_images[0]['url'])->toBe('https://ik.imagekit.io/snad/proof1.jpg');
});

it('rejects a duplicate external payment within the 1-hour window (M-8)', function () {
    $client = User::factory()->client()->create();
    $order = Order::factory()->create(['client_id' => $client->id]);

    $this->service->recordPayment(
        order: $order,
        recorder: $client,
        amountInPesewas: 50000,
        method: ExternalPaymentMethod::DirectMomo,
        paidAt: now()->toDateString(),
    );

    expect(fn () => $this->service->recordPayment(
        order: $order,
        recorder: $client,
        amountInPesewas: 50000,
        method: ExternalPaymentMethod::DirectMomo,
        paidAt: now()->toDateString(),
    ))->toThrow(ValidationException::class, 'matching payment was already recorded');

    expect(ExternalPayment::where('order_id', $order->id)->count())->toBe(1);
});

it('allows re-recording the same amount after the rejected attempt is dismissed', function () {
    $client = User::factory()->client()->create();
    $designer = User::factory()->designer()->create();
    $order = Order::factory()->create([
        'client_id' => $client->id,
        'designer_id' => $designer->id,
    ]);

    $first = $this->service->recordPayment(
        order: $order,
        recorder: $client,
        amountInPesewas: 50000,
        method: ExternalPaymentMethod::DirectMomo,
        paidAt: now()->toDateString(),
    );

    // Designer rejects -> the duplicate guard should ignore rejected rows.
    $this->service->rejectPayment($first, $designer, 'Wrong amount');

    $second = $this->service->recordPayment(
        order: $order,
        recorder: $client,
        amountInPesewas: 50000,
        method: ExternalPaymentMethod::DirectMomo,
        paidAt: now()->toDateString(),
    );

    expect($second->id)->not->toBe($first->id);
});

// ── Slice 4: designer auto-confirm + role expansion ────────────────

it('auto-confirms an offline payment when the designer is the recorder', function () {
    $client = User::factory()->client()->create();
    $designer = User::factory()->designer()->create();
    $order = Order::factory()->create([
        'client_id' => $client->id,
        'designer_id' => $designer->id,
    ]);

    $payment = $this->service->recordPayment(
        order: $order,
        recorder: $designer,
        amountInPesewas: 25_000,
        method: ExternalPaymentMethod::Cash,
        paidAt: '2026-02-28',
        notes: 'Walk-in cash at shop',
    );

    expect($payment->status)->toBe(ExternalPaymentStatus::Confirmed)
        ->and($payment->recorded_by)->toBe($designer->id)
        ->and($payment->confirmed_by)->toBe($designer->id);
});

it('keeps client-recorded offline payments pending so the designer can confirm', function () {
    $client = User::factory()->client()->create();
    $designer = User::factory()->designer()->create();
    $order = Order::factory()->create([
        'client_id' => $client->id,
        'designer_id' => $designer->id,
    ]);

    $payment = $this->service->recordPayment(
        order: $order,
        recorder: $client,
        amountInPesewas: 25_000,
        method: ExternalPaymentMethod::DirectMomo,
        paidAt: '2026-02-28',
    );

    expect($payment->status)->toBe(ExternalPaymentStatus::Pending)
        ->and($payment->confirmed_by)->toBeNull();
});

it('reduces depositOwed immediately when the designer auto-confirms an offline payment', function () {
    $client = User::factory()->client()->create();
    $designer = User::factory()->designer()->create();
    $order = Order::factory()->create([
        'client_id' => $client->id,
        'designer_id' => $designer->id,
        'status' => 'confirmed',
        'confirmed_price' => 100_000,
    ]);

    // Sanity: with no payments, deposit (50/50 fallback) is owed.
    expect($order->fresh()->payment_summary['deposit_owed'])->toBe(50_000);

    $this->service->recordPayment(
        order: $order,
        recorder: $designer,
        amountInPesewas: 50_000,
        method: ExternalPaymentMethod::DirectMomo,
        paidAt: '2026-02-28',
    );

    $order->refresh()->load(['payments', 'externalPayments', 'paymentScheduleItems']);
    expect($order->payment_summary['deposit_owed'])->toBe(0)
        ->and($order->payment_summary['total_paid_external'])->toBe(50_000);
});
