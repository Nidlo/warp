<?php

declare(strict_types=1);

use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Enums\PayoutStatus;
use App\Filament\Resources\OrderResource;
use App\Filament\Resources\OrderResource\Pages\ListOrders;
use App\Filament\Resources\OrderResource\Pages\ViewOrder;
use App\Models\AuditLog;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Payout;
use App\Models\User;
use App\Services\Payment\PaymentService;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    foreach (['user.view', 'payment.view', 'refund.issue'] as $name) {
        Permission::firstOrCreate(['name' => $name, 'guard_name' => 'web']);
    }

    Role::firstOrCreate(['name' => 'super-admin', 'guard_name' => 'web']);

    $support = Role::firstOrCreate(['name' => 'support', 'guard_name' => 'web']);
    $support->syncPermissions(['user.view']);

    $finance = Role::firstOrCreate(['name' => 'finance', 'guard_name' => 'web']);
    $finance->syncPermissions(['payment.view']);

    $moderator = Role::firstOrCreate(['name' => 'moderator', 'guard_name' => 'web']);
    $moderator->syncPermissions([]);

    $this->admin = User::factory()->create();
    $this->admin->assignRole('super-admin');

    $this->support = User::factory()->create();
    $this->support->assignRole('support');

    $this->finance = User::factory()->create();
    $this->finance->assignRole('finance');

    $this->moderator = User::factory()->create();
    $this->moderator->assignRole('moderator');

    $this->client = User::factory()->client()->create();
    $this->designer = User::factory()->designer()->create();

    $this->order = Order::factory()->create([
        'client_id' => $this->client->id,
        'designer_id' => $this->designer->id,
        'status' => OrderStatus::Sewing,
        'confirmed_price' => 80_000,
    ]);

    Filament::setCurrentPanel(Filament::getPanel('admin'));
});

// ── List query (QA-AD-ORDER-001) ───────────────────────────────────

it('eager-loads client and designer on the order list query (no N+1)', function (): void {
    $records = OrderResource::getEloquentQuery()
        ->where('id', $this->order->id)
        ->get();

    expect($records)->toHaveCount(1);
    expect($records->first()->relationLoaded('client'))->toBeTrue();
    expect($records->first()->relationLoaded('designer'))->toBeTrue();
});

it('exposes no bulk actions on OrderResource', function (): void {
    expect(OrderResource::table(
        new \Filament\Tables\Table(\Mockery::mock(\Filament\Tables\Contracts\HasTable::class))
    )->getBulkActions())->toBe([]);
});

it('exposes no create page on OrderResource', function (): void {
    expect(OrderResource::getPages())->toHaveKeys(['index', 'view'])
        ->and(OrderResource::getPages())->not->toHaveKey('create');
});

it('renders the order list as support role', function (): void {
    $this->actingAs($this->support);

    Livewire\Livewire::test(ListOrders::class)
        ->assertCanSeeTableRecords([$this->order]);
});

// ── Emergency edit status (QA-AD-ORDER-003) ────────────────────────

it('audit-logs an emergency status edit by super-admin', function (): void {
    $this->actingAs($this->admin);

    Livewire\Livewire::test(ViewOrder::class, ['record' => $this->order->getKey()])
        ->callAction('emergency_edit_status', data: [
            'to_status' => OrderStatus::Ready->value,
            'reason' => 'Designer device offline 7 days; client confirmed completion via support call.',
        ]);

    $fresh = $this->order->fresh();
    expect($fresh->status)->toBe(OrderStatus::Ready);

    $log = AuditLog::query()->where('action', 'order.emergency_edit')->first();
    expect($log)->not->toBeNull();
    expect($log->actor_id)->toBe($this->admin->id);
    expect($log->metadata['from_status'])->toBe(OrderStatus::Sewing->value);
    expect($log->metadata['to_status'])->toBe(OrderStatus::Ready->value);
    expect($log->metadata['reason'])->toContain('offline');
});

it('writes an OrderUpdate row tagged with the admin actor on emergency edit', function (): void {
    $this->actingAs($this->admin);

    Livewire\Livewire::test(ViewOrder::class, ['record' => $this->order->getKey()])
        ->callAction('emergency_edit_status', data: [
            'to_status' => OrderStatus::Ready->value,
            'reason' => 'Designer device offline 7 days; ops resolved by phone.',
        ]);

    $update = $this->order->updates()->latest('created_at')->first();
    expect($update)->not->toBeNull();
    expect($update->updated_by)->toBe($this->admin->id);
    expect($update->from_status)->toBe(OrderStatus::Sewing);
    expect($update->to_status)->toBe(OrderStatus::Ready);
    expect($update->notes)->toContain('[ADMIN OVERRIDE]');
});

it('denies emergency edit to support role (Policy)', function (): void {
    expect($this->support->can('emergencyEdit', $this->order))->toBeFalse();
    expect($this->finance->can('emergencyEdit', $this->order))->toBeFalse();
    expect($this->moderator->can('emergencyEdit', $this->order))->toBeFalse();
    expect($this->admin->can('emergencyEdit', $this->order))->toBeTrue();
});

// ── Refund + clawback (QA-AD-ORDER-004) ────────────────────────────

it('refunds successful payments and claws back successful payouts', function (): void {
    $payment = Payment::factory()->success()->create([
        'order_id' => $this->order->id,
        'payer_id' => $this->client->id,
        'amount' => 40_000,
    ]);

    $payout = Payout::factory()->success()->create([
        'payment_id' => $payment->id,
        'order_id' => $this->order->id,
        'designer_id' => $this->designer->id,
        'gross_amount' => 40_000,
        'platform_fee' => 4_000,
        'net_amount' => 36_000,
    ]);

    // Mock PaymentService::initiateRefund so we don't hit Moolre / Paystack.
    $serviceMock = Mockery::mock(PaymentService::class);
    $serviceMock->shouldReceive('initiateRefund')
        ->once()
        ->andReturnUsing(function (Payment $p): Payment {
            $p->forceFill(['status' => PaymentStatus::Refunded->value, 'metadata' => ['refunded_amount_pesewas' => $p->refundableAmount()]])->save();

            return $p;
        });
    app()->instance(PaymentService::class, $serviceMock);

    $this->actingAs($this->admin);

    Livewire\Livewire::test(ViewOrder::class, ['record' => $this->order->getKey()])
        ->callAction('refund_with_clawback', data: [
            'reason' => 'Dispute resolved in client favour; quality issue confirmed.',
        ]);

    $log = AuditLog::query()->where('action', 'order.refund_with_clawback')->first();
    expect($log)->not->toBeNull();
    expect($log->actor_id)->toBe($this->admin->id);
    expect($log->metadata['refunded_payments'])->toBe(1);
    expect($log->metadata['clawback_payouts'])->toBe(1);
    expect($log->metadata['clawback_total_pesewas'])->toBe(36_000);
    expect($log->metadata['reason'])->toContain('Dispute');

    // Designer wallet should be debited 36_000 (negative or zero balance)
    expect($this->designer->fresh()->balanceInt)->toBe(-36_000);
});

it('takes back a failed payout\'s wallet credit and closes it', function (): void {
    $payment = Payment::factory()->success()->create([
        'order_id' => $this->order->id,
        'payer_id' => $this->client->id,
    ]);
    $payout = Payout::factory()->failed()->create([
        'payment_id' => $payment->id,
        'order_id' => $this->order->id,
        'designer_id' => $this->designer->id,
    ]);

    $serviceMock = Mockery::mock(PaymentService::class);
    $serviceMock->shouldReceive('initiateRefund')->once()->andReturnUsing(function (Payment $p): Payment {
        $p->forceFill(['status' => PaymentStatus::Refunded->value, 'metadata' => ['refunded_amount_pesewas' => $p->refundableAmount()]])->save();

        return $p;
    });
    app()->instance(PaymentService::class, $serviceMock);

    $this->actingAs($this->admin);

    Livewire\Livewire::test(ViewOrder::class, ['record' => $this->order->getKey()])
        ->callAction('refund_with_clawback', data: [
            'reason' => 'Failed payout: the money is still in the designer wallet.',
        ]);

    $log = AuditLog::query()->where('action', 'order.refund_with_clawback')->first();
    expect($log->metadata['refunded_payments'])->toBe(1);
    expect($log->metadata['clawback_payouts'])->toBe(1);
    expect($payout->fresh()->status)->toBe(PayoutStatus::Refunded);
});

it('does not claw back when the refund is not confirmed', function (): void {
    $payment = Payment::factory()->success()->create([
        'order_id' => $this->order->id,
        'payer_id' => $this->client->id,
    ]);
    Payout::factory()->success()->create([
        'payment_id' => $payment->id,
        'order_id' => $this->order->id,
        'designer_id' => $this->designer->id,
    ]);

    $serviceMock = Mockery::mock(PaymentService::class);
    $serviceMock->shouldReceive('initiateRefund')->once()->andReturn($payment);
    app()->instance(PaymentService::class, $serviceMock);

    $this->actingAs($this->admin);

    Livewire\Livewire::test(ViewOrder::class, ['record' => $this->order->getKey()])
        ->callAction('refund_with_clawback', data: [
            'reason' => 'Gateway rejected the refund; designer must not be debited.',
        ]);

    $log = AuditLog::query()->where('action', 'order.refund_with_clawback')->first();
    expect($log->metadata['refund_failures'])->toBe(1);
    expect($log->metadata['clawback_payouts'])->toBe(0);
    expect($this->designer->fresh()->balanceInt)->toBe(0);
});

it('denies refund to non-super-admin (Policy)', function (): void {
    expect($this->support->can('refund', $this->order))->toBeFalse();
    expect($this->finance->can('refund', $this->order))->toBeFalse();
    expect($this->moderator->can('refund', $this->order))->toBeFalse();
    expect($this->admin->can('refund', $this->order))->toBeTrue();
});

// ── View permissions (QA-AD-ORDER-005) ─────────────────────────────

it('grants view to support and finance roles, denies moderator without permissions', function (): void {
    expect($this->support->can('view', $this->order))->toBeTrue();
    expect($this->finance->can('view', $this->order))->toBeTrue();
    expect($this->moderator->can('view', $this->order))->toBeFalse();
    expect($this->admin->can('view', $this->order))->toBeTrue();
});

// ── Open dispute ──────────────────────────────────────────────────

it('opens an audit-logged dispute on the order', function (): void {
    $this->actingAs($this->admin);

    Livewire\Livewire::test(ViewOrder::class, ['record' => $this->order->getKey()])
        ->callAction('open_dispute', data: ['reason' => 'Client reports the garment does not match the agreed style.']);

    $dispute = App\Models\Dispute::query()->where('order_id', $this->order->id)->sole();
    expect($dispute->status)->toBe(App\Enums\DisputeStatus::Open)
        ->and($dispute->opened_by)->toBe($this->admin->id);
    expect(AuditLog::query()->where('action', 'dispute.opened')->exists())->toBeTrue();
});

it('hides open dispute while one is already open', function (): void {
    App\Models\Dispute::factory()->create(['order_id' => $this->order->id, 'opened_by' => $this->client->id]);
    $this->actingAs($this->admin);

    Livewire\Livewire::test(ViewOrder::class, ['record' => $this->order->getKey()])
        ->assertActionHidden('open_dispute');
});

it('does not offer open dispute to staff without dispute or user access', function (): void {
    $staff = User::factory()->create();

    expect($staff->can('openDispute', App\Models\Dispute::class))->toBeFalse();

    $staff->givePermissionTo(Spatie\Permission\Models\Permission::firstOrCreate(['name' => 'dispute.view', 'guard_name' => 'web']));

    expect($staff->fresh()->can('openDispute', App\Models\Dispute::class))->toBeTrue();
});

it('renders a paused order on the list and the view page with the warning badge', function (): void {
    $this->order->update(['status' => OrderStatus::Paused]);
    $this->actingAs($this->admin);

    Livewire\Livewire::test(ListOrders::class)
        ->assertSuccessful()
        ->assertCanSeeTableRecords([$this->order])
        ->assertSeeHtml('fi-color-warning');

    Livewire\Livewire::test(ViewOrder::class, ['record' => $this->order->getKey()])
        ->assertSuccessful()
        ->assertSee('paused');
});
