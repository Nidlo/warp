<?php

declare(strict_types=1);

use App\Enums\DisputeResolution;
use App\Enums\DisputeStatus;
use App\Enums\PaymentStatus;
use App\Models\AuditLog;
use App\Models\Dispute;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Payout;
use App\Models\User;
use App\Services\Dispute\DisputeService;
use App\Services\Payment\PaymentService;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->client = User::factory()->client()->create();
    $this->designer = User::factory()->designer()->create();
    $this->admin = User::factory()->create();

    $this->order = Order::factory()->create([
        'client_id' => $this->client->id,
        'designer_id' => $this->designer->id,
        'confirmed_price' => 60_000,
    ]);
});

it('opens a dispute and audit-logs dispute.opened', function (): void {
    $service = app(DisputeService::class);

    $dispute = $service->openDispute($this->order, $this->client, 'Garment did not match the agreed style.');

    expect($dispute->status)->toBe(DisputeStatus::Open);
    expect($dispute->order_id)->toBe($this->order->id);
    expect($dispute->opened_by)->toBe($this->client->id);
    expect($dispute->opened_at)->not->toBeNull();

    $log = AuditLog::query()->where('action', 'dispute.opened')->first();
    expect($log)->not->toBeNull();
    expect($log->metadata['reason'])->toContain('agreed style');
});

it('assigns a dispute and transitions to investigating', function (): void {
    $service = app(DisputeService::class);
    $dispute = Dispute::factory()->open()->create([
        'order_id' => $this->order->id,
        'opened_by' => $this->client->id,
    ]);

    $assigned = $service->assignTo($dispute, $this->admin);

    expect($assigned->status)->toBe(DisputeStatus::Investigating);
    expect($assigned->assigned_to)->toBe($this->admin->id);

    $log = AuditLog::query()->where('action', 'dispute.assigned')->first();
    expect($log)->not->toBeNull();
});

it('resolves with NoAction without firing the refund cascade', function (): void {
    $service = app(DisputeService::class);
    $dispute = Dispute::factory()->investigating()->create([
        'order_id' => $this->order->id,
        'opened_by' => $this->client->id,
    ]);

    Payment::factory()->success()->create([
        'order_id' => $this->order->id,
        'payer_id' => $this->client->id,
        'amount' => 60_000,
    ]);

    $resolved = $service->resolve(
        $dispute,
        $this->admin,
        DisputeResolution::NoAction,
        null,
        'Investigation found no fault on either side.',
    );

    expect($resolved->status)->toBe(DisputeStatus::Resolved);
    expect($resolved->resolution)->toBe(DisputeResolution::NoAction);

    // Designer wallet should NOT be touched.
    expect($this->designer->fresh()->balanceInt)->toBe(0);

    $log = AuditLog::query()->where('action', 'dispute.resolved')->first();
    expect($log)->not->toBeNull();
    expect($log->metadata['cascade'])->toBeNull();
});

it('resolves with Refund and triggers refund + designer wallet clawback', function (): void {
    $payment = Payment::factory()->success()->create([
        'order_id' => $this->order->id,
        'payer_id' => $this->client->id,
        'amount' => 60_000,
    ]);
    Payout::factory()->success()->create([
        'payment_id' => $payment->id,
        'order_id' => $this->order->id,
        'designer_id' => $this->designer->id,
        'gross_amount' => 60_000,
        'platform_fee' => 6_000,
        'net_amount' => 54_000,
    ]);

    $serviceMock = Mockery::mock(PaymentService::class);
    $serviceMock->shouldReceive('initiateRefund')
        ->once()
        ->andReturnUsing(function (Payment $p): Payment {
            $p->forceFill(['status' => PaymentStatus::Refunded->value, 'metadata' => ['refunded_amount_pesewas' => $p->refundableAmount()]])->save();

            return $p;
        });
    app()->instance(PaymentService::class, $serviceMock);

    $service = app(DisputeService::class);
    $dispute = Dispute::factory()->investigating()->create([
        'order_id' => $this->order->id,
        'opened_by' => $this->client->id,
    ]);

    $service->resolve(
        $dispute,
        $this->admin,
        DisputeResolution::Refund,
        null,
        'Designer failed to deliver; full refund issued.',
    );

    expect($this->designer->fresh()->balanceInt)->toBe(-54_000);

    $log = AuditLog::query()->where('action', 'dispute.resolved')->first();
    expect($log->metadata['cascade']['refunded_payments'])->toBe(1);
    expect($log->metadata['cascade']['clawback_payouts'])->toBe(1);
    expect($log->metadata['cascade']['clawback_total_pesewas'])->toBe(54_000);
});

it('refuses to resolve a closed dispute', function (): void {
    $service = app(DisputeService::class);
    $dispute = Dispute::factory()->closed()->create([
        'order_id' => $this->order->id,
        'opened_by' => $this->client->id,
    ]);

    expect(fn () => $service->resolve(
        $dispute,
        $this->admin,
        DisputeResolution::NoAction,
        null,
        'attempt to resolve closed dispute',
    ))->toThrow(RuntimeException::class);
});

it('closes a resolved dispute and audit-logs', function (): void {
    $service = app(DisputeService::class);
    $dispute = Dispute::factory()->resolved()->create([
        'order_id' => $this->order->id,
        'opened_by' => $this->client->id,
    ]);

    $closed = $service->close($dispute, $this->admin);

    expect($closed->status)->toBe(DisputeStatus::Closed);
    expect($closed->closed_at)->not->toBeNull();

    $log = AuditLog::query()->where('action', 'dispute.closed')->first();
    expect($log)->not->toBeNull();
});

it('fanouts in-app notifications to both client and designer on resolve', function (): void {
    $service = app(DisputeService::class);
    $dispute = Dispute::factory()->investigating()->create([
        'order_id' => $this->order->id,
        'opened_by' => $this->client->id,
    ]);

    $service->resolve(
        $dispute,
        $this->admin,
        DisputeResolution::NoAction,
        null,
        'Investigation complete; notifying both parties.',
    );

    // NotificationService writes to the in-app feed (notifications table).
    $clientFeed = $this->client->notifications()
        ->where('type', \App\Enums\NotificationType::DisputeResolved->value)
        ->first();
    $designerFeed = $this->designer->notifications()
        ->where('type', \App\Enums\NotificationType::DisputeResolved->value)
        ->first();

    expect($clientFeed)->not->toBeNull();
    expect($designerFeed)->not->toBeNull();
    expect($clientFeed->title)->toBe('Dispute resolved');
});
