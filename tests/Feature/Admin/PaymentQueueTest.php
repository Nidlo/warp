<?php

declare(strict_types=1);

use App\Enums\PaymentProvider;
use App\Enums\PaymentStatus;
use App\Filament\Resources\PaymentResource;
use App\Filament\Resources\PaymentResource\Pages\ListPayments;
use App\Filament\Resources\PaymentResource\Pages\ViewPayment;
use App\Filament\Resources\RefundResource;
use App\Filament\Resources\RefundResource\Pages\ListRefunds;
use App\Filament\Resources\RefundResource\Pages\ViewRefund;
use App\Models\AuditLog;
use App\Models\Order;
use App\Models\Payment;
use App\Models\User;
use App\Services\Payment\PaymentService;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    foreach (['payment.view', 'payment.reconcile', 'refund.view', 'refund.issue'] as $name) {
        Permission::firstOrCreate(['name' => $name, 'guard_name' => 'web']);
    }

    Role::firstOrCreate(['name' => 'super-admin', 'guard_name' => 'web']);
    $finance = Role::firstOrCreate(['name' => 'finance', 'guard_name' => 'web']);
    $finance->syncPermissions(['payment.view', 'payment.reconcile', 'refund.view', 'refund.issue']);

    $support = Role::firstOrCreate(['name' => 'support', 'guard_name' => 'web']);
    $support->syncPermissions(['payment.view']); // read-only

    $this->admin = User::factory()->create();
    $this->admin->assignRole('super-admin');

    $this->finance = User::factory()->create();
    $this->finance->assignRole('finance');

    $this->support = User::factory()->create();
    $this->support->assignRole('support');

    $this->client = User::factory()->client()->create();
    $this->designer = User::factory()->designer()->create();
    $this->order = Order::factory()->create([
        'client_id' => $this->client->id,
        'designer_id' => $this->designer->id,
    ]);

    Filament::setCurrentPanel(Filament::getPanel('admin'));
});

// ── List query (QA-AD-PAY-001) ────────────────────────────────────

it('lists payments newest-first with eager-loaded order + payer', function (): void {
    Payment::factory()
        ->count(3)
        ->paystack()
        ->success()
        ->sequence(
            ['created_at' => now()->subDays(2)],
            ['created_at' => now()->subDay()],
            ['created_at' => now()->subHour()],
        )
        ->create([
            'order_id' => $this->order->id,
            'payer_id' => $this->client->id,
        ]);

    $records = PaymentResource::getEloquentQuery()
        ->orderByDesc('created_at')
        ->get();

    expect($records)->toHaveCount(3);
    expect($records->first()->relationLoaded('order'))->toBeTrue();
    expect($records->first()->relationLoaded('payer'))->toBeTrue();
    expect($records->first()->created_at->gt($records->last()->created_at))->toBeTrue();
});

// ── Money formatting ──────────────────────────────────────────────

it('formats pesewas as GHS with 2 decimal places', function (): void {
    expect(PaymentResource::formatGhs(50_000))->toBe('GHS 500.00');
    expect(PaymentResource::formatGhs(99))->toBe('GHS 0.99');
    expect(PaymentResource::formatGhs(0))->toBe('GHS 0.00');
    expect(PaymentResource::formatGhs(null))->toBe('-');
});

// ── Refund happy path - Paystack (QA-AD-PAY-003) ──────────────────

it('refunds a successful Paystack payment via PaymentService', function (): void {
    $payment = Payment::factory()
        ->paystack()
        ->success()
        ->card()
        ->create([
            'order_id' => $this->order->id,
            'payer_id' => $this->client->id,
            'amount' => 50_000,
        ]);

    // Mock PaymentService so we don't hit a real Paystack endpoint.
    $this->mock(PaymentService::class, function ($mock): void {
        $mock->shouldReceive('initiateRefund')
            ->once()
            ->andReturnUsing(function (Payment $p): Payment {
                $p->update(['status' => PaymentStatus::Refunded, 'refunded_at' => now()]);

                return $p->refresh();
            });
    });

    $this->actingAs($this->finance);

    Livewire\Livewire::test(ViewPayment::class, ['record' => $payment->getKey()])
        ->callAction('refund', data: ['reason' => 'Customer escalation: garment never delivered']);

    $fresh = $payment->fresh();
    expect($fresh->status)->toBe(PaymentStatus::Refunded);
    expect($fresh->refund_reason)->toBe('Customer escalation: garment never delivered');
    expect($fresh->refunded_at)->not->toBeNull();
});

it('writes audit_logs row when refund issued', function (): void {
    $payment = Payment::factory()
        ->paystack()
        ->success()
        ->create([
            'order_id' => $this->order->id,
            'payer_id' => $this->client->id,
        ]);

    $this->mock(PaymentService::class, function ($mock): void {
        $mock->shouldReceive('initiateRefund')
            ->once()
            ->andReturnUsing(function (Payment $p): Payment {
                $p->update(['status' => PaymentStatus::Refunded, 'refunded_at' => now()]);

                return $p->refresh();
            });
    });

    $this->actingAs($this->finance);

    Livewire\Livewire::test(ViewPayment::class, ['record' => $payment->getKey()])
        ->callAction('refund', data: ['reason' => 'Order disputed via support ticket #123']);

    $log = AuditLog::query()->where('action', 'payment.refunded')->first();
    expect($log)->not->toBeNull();
    expect($log->actor_id)->toBe($this->finance->id);
    expect($log->subject_type)->toBe(Payment::class);
    expect($log->subject_id)->toBe($payment->id);
    expect($log->metadata['reason'])->toBe('Order disputed via support ticket #123');
});

// ── Refund Moolre - transfer back to the paying number ───────────

it('refunds a Moolre payment by transferring it back to the paying number', function (): void {
    $payment = Payment::factory()
        ->moolre()
        ->success()
        ->momoMtn()
        ->create([
            'order_id' => $this->order->id,
            'payer_id' => $this->client->id,
            'metadata' => ['payer_msisdn' => '233241234567'],
        ]);

    Http::fake([
        '*/open/transact/transfer' => Http::response([
            'status' => '1',
            'message' => 'Pay out Successful',
            'data' => ['transactionid' => 'MR-REFUND-1', 'txstatus' => 1],
        ]),
    ]);

    $this->actingAs($this->finance);

    Livewire\Livewire::test(ViewPayment::class, ['record' => $payment->getKey()])
        ->callAction('refund', data: ['reason' => 'Customer requested via WhatsApp']);

    $fresh = $payment->fresh();
    expect($fresh->status)->toBe(PaymentStatus::Refunded);
    expect($fresh->refund_reason)->toBe('Customer requested via WhatsApp');
    Http::assertSent(fn ($request) => str_contains($request->url(), '/open/transact/transfer')
        && $request['receiver'] === '0241234567');

    expect(AuditLog::query()->where('action', 'payment.refunded')->exists())->toBeTrue();
});

it('hides the refund action on already-refunded payments', function (): void {
    $payment = Payment::factory()
        ->paystack()
        ->create([
            'order_id' => $this->order->id,
            'payer_id' => $this->client->id,
            'status' => PaymentStatus::Refunded,
            'refunded_at' => now(),
        ]);

    $this->actingAs($this->finance);

    Livewire\Livewire::test(ViewPayment::class, ['record' => $payment->getKey()])
        ->assertActionHidden('refund');
});

it('hides the refund action on failed payments', function (): void {
    $payment = Payment::factory()
        ->paystack()
        ->failed()
        ->create([
            'order_id' => $this->order->id,
            'payer_id' => $this->client->id,
        ]);

    $this->actingAs($this->finance);

    Livewire\Livewire::test(ViewPayment::class, ['record' => $payment->getKey()])
        ->assertActionHidden('refund');
});

// ── Permission denied (QA-AD-PAY-001 + Policy coverage) ──────────

it('denies refund to support role (read-only)', function (): void {
    $payment = Payment::factory()
        ->paystack()
        ->success()
        ->create([
            'order_id' => $this->order->id,
            'payer_id' => $this->client->id,
        ]);

    expect($this->support->can('refund', $payment))->toBeFalse();
    expect($this->support->can('view', $payment))->toBeTrue();
});

it('grants refund to finance role', function (): void {
    $payment = Payment::factory()
        ->paystack()
        ->success()
        ->create([
            'order_id' => $this->order->id,
            'payer_id' => $this->client->id,
        ]);

    expect($this->finance->can('refund', $payment))->toBeTrue();
    expect($this->finance->can('reconcile', $payment))->toBeTrue();
});

// ── Open in provider dashboard (QA-AD-PAY-005) ────────────────────

it('builds the Moolre dashboard URL with the gateway reference', function (): void {
    $template = config('admin.provider_dashboard_urls.moolre');
    expect($template)->toContain(':reference');

    $url = str_replace(':reference', 'TXN-ABC-123', $template);
    expect($url)->toContain('TXN-ABC-123');
    expect($url)->toContain('moolre');
});

it('builds the Paystack dashboard URL with the gateway reference', function (): void {
    $template = config('admin.provider_dashboard_urls.paystack');
    expect($template)->toContain(':reference');

    $url = str_replace(':reference', 'STITCH-12345678-1700000000', $template);
    expect($url)->toContain('STITCH-12345678');
    expect($url)->toContain('paystack');
});

// ── Investigate replay (QA-AD-PAY-006) ────────────────────────────

it('hides investigate-replay action when applied_event_ids has 0 or 1 entries', function (): void {
    $payment = Payment::factory()
        ->paystack()
        ->success()
        ->create([
            'order_id' => $this->order->id,
            'payer_id' => $this->client->id,
            'metadata' => ['applied_event_ids' => ['evt_only_one']],
        ]);

    $this->actingAs($this->finance);

    Livewire\Livewire::test(ViewPayment::class, ['record' => $payment->getKey()])
        ->assertActionHidden('investigate_replay');
});

it('shows investigate-replay action when applied_event_ids has > 1 entries', function (): void {
    $payment = Payment::factory()
        ->paystack()
        ->success()
        ->create([
            'order_id' => $this->order->id,
            'payer_id' => $this->client->id,
            'metadata' => ['applied_event_ids' => ['evt_first', 'evt_replayed']],
        ]);

    $this->actingAs($this->finance);

    Livewire\Livewire::test(ViewPayment::class, ['record' => $payment->getKey()])
        ->assertActionVisible('investigate_replay');
});

// ── RefundResource - list scoped to Refunded ──────────────────────

it('lists only refunded payments on the Refunds resource', function (): void {
    Payment::factory()->paystack()->success()->create([
        'order_id' => $this->order->id,
        'payer_id' => $this->client->id,
    ]);
    Payment::factory()->paystack()->failed()->create([
        'order_id' => $this->order->id,
        'payer_id' => $this->client->id,
    ]);
    Payment::factory()->paystack()->create([
        'order_id' => $this->order->id,
        'payer_id' => $this->client->id,
        'status' => PaymentStatus::Refunded,
        'refunded_at' => now(),
    ]);
    Payment::factory()->paystack()->create([
        'order_id' => $this->order->id,
        'payer_id' => $this->client->id,
        'status' => PaymentStatus::Refunded,
        'refunded_at' => now(),
    ]);

    $records = RefundResource::getEloquentQuery()->get();

    expect($records)->toHaveCount(2);
    foreach ($records as $r) {
        expect($r->status)->toBe(PaymentStatus::Refunded);
    }
});

// ── Manual-verify action (QA-AD-PAY-007) ──────────────────────────

it('marks a refund as manually verified with audit + metadata', function (): void {
    $refund = Payment::factory()
        ->moolre()
        ->create([
            'order_id' => $this->order->id,
            'payer_id' => $this->client->id,
            'status' => PaymentStatus::Refunded,
            'refunded_at' => now(),
            'refund_reason' => 'Pre-existing reason',
            'metadata' => [],
        ]);

    $this->actingAs($this->finance);

    Livewire\Livewire::test(ViewRefund::class, ['record' => $refund->getKey()])
        ->callAction('mark_verified', data: ['note' => 'Confirmed in Moolre dashboard at 09:42 GMT, txn ABC123XYZ']);

    $fresh = $refund->fresh();
    expect($fresh->metadata['manually_verified'])->toBeTrue();
    expect($fresh->metadata['manual_verification_note'])->toBe('Confirmed in Moolre dashboard at 09:42 GMT, txn ABC123XYZ');
    expect($fresh->metadata['manually_verified_by'])->toBe($this->finance->id);

    $log = AuditLog::query()->where('action', 'refund.manually_verified')->first();
    expect($log)->not->toBeNull();
    expect($log->actor_id)->toBe($this->finance->id);
    expect($log->metadata['provider'])->toBe(PaymentProvider::Moolre->value);
});

it('disables mark-verified action when already verified', function (): void {
    $refund = Payment::factory()
        ->moolre()
        ->create([
            'order_id' => $this->order->id,
            'payer_id' => $this->client->id,
            'status' => PaymentStatus::Refunded,
            'refunded_at' => now(),
            'metadata' => [
                'manually_verified' => true,
                'manual_verification_note' => 'previously verified',
                'manually_verified_by' => $this->admin->id,
            ],
        ]);

    $this->actingAs($this->finance);

    Livewire\Livewire::test(ViewRefund::class, ['record' => $refund->getKey()])
        ->assertActionDisabled('mark_verified');
});

// ── No bulk actions ───────────────────────────────────────────────

it('exposes no bulk actions on PaymentResource', function (): void {
    expect(PaymentResource::table(
        new \Filament\Tables\Table(\Mockery::mock(\Filament\Tables\Contracts\HasTable::class))
    )->getBulkActions())->toBe([]);
});

it('exposes no bulk actions on RefundResource', function (): void {
    expect(RefundResource::table(
        new \Filament\Tables\Table(\Mockery::mock(\Filament\Tables\Contracts\HasTable::class))
    )->getBulkActions())->toBe([]);
});

// ── Payment status colours and metadata JSON ──────────────────────

it('shows a pending payment with the info status badge', function (): void {
    $payment = Payment::factory()->paystack()->create([
        'order_id' => $this->order->id,
        'payer_id' => $this->client->id,
        'status' => PaymentStatus::Pending,
    ]);

    $this->actingAs($this->admin);

    Livewire\Livewire::test(ListPayments::class)
        ->assertCanSeeTableRecords([$payment])
        ->assertSeeHtml('fi-color-info');
});

it('renders payment metadata as monospace JSON that keeps its line breaks', function (): void {
    $payment = Payment::factory()->paystack()->success()->create([
        'order_id' => $this->order->id,
        'payer_id' => $this->client->id,
        'metadata' => ['applied_event_ids' => ['evt_1']],
    ]);

    $this->actingAs($this->admin);

    Livewire\Livewire::test(ViewPayment::class, ['record' => $payment->getKey()])
        ->assertSee('applied_event_ids')
        ->assertSeeHtml('white-space: pre-wrap');
});

// ── Refund list badges and metadata JSON ──────────────────────────

it('shows refund verification badges on the list and pre-wrapped JSON on the view', function (): void {
    $verified = Payment::factory()->moolre()->create([
        'order_id' => $this->order->id,
        'payer_id' => $this->client->id,
        'status' => PaymentStatus::Refunded,
        'refunded_at' => now(),
        'metadata' => ['manually_verified' => true],
    ]);

    $this->actingAs($this->admin);

    Livewire\Livewire::test(ListRefunds::class)
        ->assertCanSeeTableRecords([$verified])
        ->assertSee('Yes');

    Livewire\Livewire::test(ViewRefund::class, ['record' => $verified->getKey()])
        ->assertSee('manually_verified')
        ->assertSeeHtml('white-space: pre-wrap');
});
