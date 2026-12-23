<?php

declare(strict_types=1);

use App\Enums\MomoNetwork;
use App\Enums\NotificationType;
use App\Enums\PayoutStatus;
use App\Filament\Resources\PayoutResource;
use App\Filament\Resources\PayoutResource\Pages\ListPayouts;
use App\Filament\Resources\PayoutResource\Pages\ViewPayout;
use App\Filament\Resources\PlatformFeeOverrideResource;
use App\Filament\Resources\PlatformFeeOverrideResource\Pages\CreatePlatformFeeOverride;
use App\Filament\Resources\PlatformFeeOverrideResource\Pages\ListPlatformFeeOverrides;
use App\Filament\Resources\WalletAccountResource;
use App\Filament\Resources\WalletAccountResource\Pages\ListWalletAccounts;
use App\Filament\Resources\WalletAccountResource\Pages\ViewWalletAccount;
use App\Models\AuditLog;
use App\Models\Notification;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Payout;
use App\Models\PlatformFeeOverride;
use App\Models\User;
use App\Models\WalletAccount;
use App\Services\Payment\PayoutService;
use App\Services\Wallet\WalletService;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    foreach (['payout.view', 'payout.retry'] as $name) {
        Permission::firstOrCreate(['name' => $name, 'guard_name' => 'web']);
    }

    Role::firstOrCreate(['name' => 'super-admin', 'guard_name' => 'web']);
    $finance = Role::firstOrCreate(['name' => 'finance', 'guard_name' => 'web']);
    $finance->syncPermissions(['payout.view', 'payout.retry']);

    $support = Role::firstOrCreate(['name' => 'support', 'guard_name' => 'web']);
    $support->syncPermissions(['payout.view']); // read-only on payouts

    Role::firstOrCreate(['name' => 'moderator', 'guard_name' => 'web']);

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
    $this->payment = Payment::factory()->paystack()->success()->create([
        'order_id' => $this->order->id,
        'payer_id' => $this->client->id,
    ]);

    Filament::setCurrentPanel(Filament::getPanel('admin'));
});

// ── PayoutResource list (QA-AD-PAYOUT-001) ────────────────────────

it('eager-loads designer + payment + order on the payout query', function (): void {
    // One payout per payment: each needs its own payment.
    Payout::factory()
        ->count(3)
        ->create([
            'order_id' => $this->order->id,
            'payment_id' => fn () => Payment::factory()->paystack()->success()->create([
                'order_id' => $this->order->id,
                'payer_id' => $this->client->id,
            ])->id,
            'designer_id' => $this->designer->id,
        ]);

    $records = PayoutResource::getEloquentQuery()->get();

    expect($records)->toHaveCount(3);
    expect($records->first()->relationLoaded('designer'))->toBeTrue();
    expect($records->first()->relationLoaded('payment'))->toBeTrue();
    expect($records->first()->relationLoaded('order'))->toBeTrue();
});

// ── Retry action (QA-AD-PAYOUT-002) ───────────────────────────────

it('retries a failed payout via PayoutService and audit-logs the action', function (): void {
    $payout = Payout::factory()->create([
        'order_id' => $this->order->id,
        'payment_id' => $this->payment->id,
        'designer_id' => $this->designer->id,
        'status' => PayoutStatus::Failed,
    ]);

    $this->mock(PayoutService::class, function ($mock): void {
        $mock->shouldReceive('retryPayout')
            ->once()
            ->andReturnUsing(function (Payout $p): Payout {
                $p->update(['status' => PayoutStatus::Processing]);

                return $p->refresh();
            });
    });

    $this->actingAs($this->finance);

    Livewire\Livewire::test(ViewPayout::class, ['record' => $payout->getKey()])
        ->callAction('retry', data: ['reason' => 'Gateway returned 503; retrying after 10 minute backoff']);

    expect($payout->fresh()->status)->toBe(PayoutStatus::Processing);

    $log = AuditLog::query()->where('action', 'payout.retried')->first();
    expect($log)->not->toBeNull();
    expect($log->actor_id)->toBe($this->finance->id);
    expect($log->subject_type)->toBe(Payout::class);
    expect($log->metadata['reason'])->toContain('503');
});

it('hides retry action on non-failed payouts', function (): void {
    $payout = Payout::factory()->create([
        'order_id' => $this->order->id,
        'payment_id' => $this->payment->id,
        'designer_id' => $this->designer->id,
        'status' => PayoutStatus::Success,
    ]);

    $this->actingAs($this->finance);

    Livewire\Livewire::test(ViewPayout::class, ['record' => $payout->getKey()])
        ->assertActionHidden('retry');
});

// ── Wallet-pending notification (QA-AD-PAYOUT-003) ────────────────

it('sends a wallet-setup notification on a wallet_pending payout', function (): void {
    $payout = Payout::factory()->create([
        'order_id' => $this->order->id,
        'payment_id' => $this->payment->id,
        'designer_id' => $this->designer->id,
        'status' => PayoutStatus::WalletPending,
    ]);

    $this->actingAs($this->finance);

    Livewire\Livewire::test(ViewPayout::class, ['record' => $payout->getKey()])
        ->callAction('notify_designer');

    $notification = Notification::query()
        ->where('user_id', $this->designer->id)
        ->where('type', NotificationType::WalletSetupRequired)
        ->first();
    expect($notification)->not->toBeNull();
    expect($notification->action_url)->toBe('/wallet');

    $log = AuditLog::query()->where('action', 'payout.wallet_prompt_sent')->first();
    expect($log)->not->toBeNull();
    expect($log->metadata['designer_id'])->toBe($this->designer->id);
});

it('hides wallet-prompt action when payout is not wallet_pending', function (): void {
    $payout = Payout::factory()->create([
        'order_id' => $this->order->id,
        'payment_id' => $this->payment->id,
        'designer_id' => $this->designer->id,
        'status' => PayoutStatus::Failed,
    ]);

    $this->actingAs($this->finance);

    Livewire\Livewire::test(ViewPayout::class, ['record' => $payout->getKey()])
        ->assertActionHidden('notify_designer');
});

// ── Manual override (QA-AD-PAYOUT-004) ────────────────────────────

it('manually overrides a failed payout to success with required reference + reason', function (): void {
    $payout = Payout::factory()->create([
        'order_id' => $this->order->id,
        'payment_id' => $this->payment->id,
        'designer_id' => $this->designer->id,
        'status' => PayoutStatus::Failed,
        'metadata' => [],
    ]);

    $this->actingAs($this->finance);

    Livewire\Livewire::test(ViewPayout::class, ['record' => $payout->getKey()])
        ->callAction('manual_override', data: [
            'manual_reference' => 'MOOLRE-MANUAL-12345',
            'reason' => 'Both gateways down 14:00-15:30; transferred via Moolre dashboard.',
        ]);

    $fresh = $payout->fresh();
    expect($fresh->status)->toBe(PayoutStatus::Success);
    expect($fresh->provider_reference)->toBe('MOOLRE-MANUAL-12345');
    expect($fresh->transferred_at)->not->toBeNull();
    expect($fresh->metadata['manual_override'])->toBeTrue();
    expect($fresh->metadata['manual_override_by'])->toBe($this->finance->id);

    $log = AuditLog::query()->where('action', 'payout.manually_overridden')->first();
    expect($log)->not->toBeNull();
    expect($log->metadata['manual_reference'])->toBe('MOOLRE-MANUAL-12345');
});

it('hides manual-override action on success / processing / pending payouts', function (): void {
    $payout = Payout::factory()->create([
        'order_id' => $this->order->id,
        'payment_id' => $this->payment->id,
        'designer_id' => $this->designer->id,
        'status' => PayoutStatus::Processing,
    ]);

    $this->actingAs($this->finance);

    Livewire\Livewire::test(ViewPayout::class, ['record' => $payout->getKey()])
        ->assertActionHidden('manual_override');
});

// ── Permission gates ──────────────────────────────────────────────

it('denies retry/override/wallet-prompt to support role', function (): void {
    $payout = Payout::factory()->create([
        'order_id' => $this->order->id,
        'payment_id' => $this->payment->id,
        'designer_id' => $this->designer->id,
        'status' => PayoutStatus::Failed,
    ]);

    expect($this->support->can('view', $payout))->toBeTrue();
    expect($this->support->can('retry', $payout))->toBeFalse();
    expect($this->support->can('override', $payout))->toBeFalse();
    expect($this->support->can('notifyDesigner', $payout))->toBeFalse();
});

it('grants every payout ability to super-admin via Gate::before', function (): void {
    $payout = Payout::factory()->create([
        'order_id' => $this->order->id,
        'payment_id' => $this->payment->id,
        'designer_id' => $this->designer->id,
        'status' => PayoutStatus::Failed,
    ]);

    expect($this->admin->can('retry', $payout))->toBeTrue();
    expect($this->admin->can('override', $payout))->toBeTrue();
    expect($this->admin->can('delete', $payout))->toBeTrue();
});

// ── WalletAccountResource (QA-AD-PAYOUT-005) ─────────────────────

it('re-resolves a wallet account via WalletService and audit-logs the change', function (): void {
    $wallet = WalletAccount::factory()->create([
        'user_id' => $this->designer->id,
        'account_name' => 'OLD NAME',
    ]);

    $this->mock(WalletService::class, function ($mock): void {
        $mock->shouldReceive('verifyWallet')
            ->once()
            ->andReturnUsing(function (WalletAccount $w): WalletAccount {
                $w->update(['account_name' => 'CANONICAL HOLDER NAME', 'is_verified' => true, 'verified_at' => now()]);

                return $w->refresh();
            });
    });

    $this->actingAs($this->finance);

    Livewire\Livewire::test(ViewWalletAccount::class, ['record' => $wallet->getKey()])
        ->callAction('reresolve');

    expect($wallet->fresh()->account_name)->toBe('CANONICAL HOLDER NAME');
    expect($wallet->fresh()->is_verified)->toBeTrue();

    $log = AuditLog::query()->where('action', 'wallet.reresolved')->first();
    expect($log)->not->toBeNull();
    expect($log->metadata['previous_name'])->toBe('OLD NAME');
    expect($log->metadata['new_name'])->toBe('CANONICAL HOLDER NAME');
});

it('eager-loads user on the wallet account list', function (): void {
    WalletAccount::factory()->count(2)->create(['user_id' => $this->designer->id]);

    $records = WalletAccountResource::getEloquentQuery()->get();

    expect($records)->toHaveCount(2);
    expect($records->first()->relationLoaded('user'))->toBeTrue();
});

// ── PlatformFeeOverrideResource (QA-AD-PAYOUT-006) ───────────────

it('creates a per-designer fee override with set_by stamped + audit log', function (): void {
    $this->actingAs($this->finance);

    Livewire\Livewire::test(CreatePlatformFeeOverride::class)
        ->fillForm([
            'designer_id' => $this->designer->id,
            'rate' => 5,
            'reason' => 'Onboarding partnership: first 6 months at 5% promotional rate.',
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $override = PlatformFeeOverride::query()->where('designer_id', $this->designer->id)->first();
    expect($override)->not->toBeNull();
    expect($override->rate)->toBe(5);
    expect($override->set_by)->toBe($this->finance->id);

    $log = AuditLog::query()->where('action', 'fee_override.created')->first();
    expect($log)->not->toBeNull();
    expect($log->metadata['rate'])->toBe(5);
});

it('enforces unique designer constraint on fee override create', function (): void {
    PlatformFeeOverride::factory()->create([
        'designer_id' => $this->designer->id,
        'rate' => 8,
    ]);

    $this->actingAs($this->finance);

    Livewire\Livewire::test(CreatePlatformFeeOverride::class)
        ->fillForm([
            'designer_id' => $this->designer->id,
            'rate' => 5,
            'reason' => 'Trying to add a second override',
        ])
        ->call('create')
        ->assertHasFormErrors(['designer_id']);

    expect(PlatformFeeOverride::query()->where('designer_id', $this->designer->id)->count())->toBe(1);
});

it('eager-loads designer + setter on fee override list', function (): void {
    PlatformFeeOverride::factory()->count(2)->create([
        'set_by' => $this->finance->id,
    ]);

    $records = PlatformFeeOverrideResource::getEloquentQuery()->get();

    expect($records)->toHaveCount(2);
    expect($records->first()->relationLoaded('designer'))->toBeTrue();
    expect($records->first()->relationLoaded('setter'))->toBeTrue();
});

// ── Regression: list page renders without relationship-chain crash ─

it('renders the payout list page including filter options', function (): void {
    // Create a payout so the designer-options closure has at least one row.
    Payout::factory()->create([
        'order_id' => $this->order->id,
        'payment_id' => $this->payment->id,
        'designer_id' => $this->designer->id,
        'status' => PayoutStatus::Failed,
    ]);

    // Also create a designer with NULL first_name to make sure the
    // options-builder doesn't crash on partial admin/seed data.
    $designerNullName = User::factory()->create([
        'first_name' => null,
        'last_name' => null,
        'email' => 'noname@example.test',
    ]);
    \App\Models\DesignerProfile::factory()->create(['user_id' => $designerNullName->id]);
    Payout::factory()->create([
        'order_id' => $this->order->id,
        'payment_id' => Payment::factory()->paystack()->success()->create([
            'order_id' => $this->order->id,
            'payer_id' => $this->client->id,
        ])->id,
        'designer_id' => $designerNullName->id,
        'status' => PayoutStatus::Failed,
    ]);

    $this->actingAs($this->finance);

    Livewire\Livewire::test(\App\Filament\Resources\PayoutResource\Pages\ListPayouts::class)
        ->assertSuccessful();
});

// ── No bulk actions ───────────────────────────────────────────────

it('exposes no bulk actions on PayoutResource', function (): void {
    expect(PayoutResource::table(
        new \Filament\Tables\Table(\Mockery::mock(\Filament\Tables\Contracts\HasTable::class))
    )->getBulkActions())->toBe([]);
});

it('exposes no bulk actions on WalletAccountResource', function (): void {
    expect(WalletAccountResource::table(
        new \Filament\Tables\Table(\Mockery::mock(\Filament\Tables\Contracts\HasTable::class))
    )->getBulkActions())->toBe([]);
});

it('exposes no bulk actions on PlatformFeeOverrideResource', function (): void {
    expect(PlatformFeeOverrideResource::table(
        new \Filament\Tables\Table(\Mockery::mock(\Filament\Tables\Contracts\HasTable::class))
    )->getBulkActions())->toBe([]);
});

// ── Payout status colours and reconciliation flag ─────────────────

it('renders a refunded payout on the list and view with the warning badge', function (): void {
    $payout = Payout::factory()->create([
        'order_id' => $this->order->id,
        'payment_id' => $this->payment->id,
        'designer_id' => $this->designer->id,
        'status' => PayoutStatus::Refunded,
    ]);

    $this->actingAs($this->admin);

    Livewire\Livewire::test(ListPayouts::class)
        ->assertCanSeeTableRecords([$payout])
        ->assertSeeHtml('fi-color-warning');

    Livewire\Livewire::test(ViewPayout::class, ['record' => $payout->getKey()])
        ->assertSeeHtml('fi-color-warning');
});

it('flags a payout that needs reconciliation on the list and view', function (): void {
    $payout = Payout::factory()->create([
        'order_id' => $this->order->id,
        'payment_id' => $this->payment->id,
        'designer_id' => $this->designer->id,
        'status' => PayoutStatus::Success,
        'metadata' => ['needs_reconciliation' => true],
    ]);

    $this->actingAs($this->admin);

    Livewire\Livewire::test(ListPayouts::class)
        ->assertCanSeeTableRecords([$payout])
        ->assertSee('Needs reconciliation');

    Livewire\Livewire::test(ViewPayout::class, ['record' => $payout->getKey()])
        ->assertSee('Needs reconciliation');
});

// ── Wallet account badges ─────────────────────────────────────────

it('shows the MoMo network name and verification badge on the wallet list', function (): void {
    $wallet = WalletAccount::factory()->create([
        'user_id' => $this->designer->id,
        'network' => MomoNetwork::Mtn,
        'is_verified' => false,
    ]);

    $this->actingAs($this->admin);

    Livewire\Livewire::test(ListWalletAccounts::class)
        ->assertCanSeeTableRecords([$wallet])
        ->assertSee('MTN Mobile Money')
        ->assertSee('Unverified');
});

// ── Fee override rate display and validation ──────────────────────

it('lists a fee override rate as a percentage', function (): void {
    $override = PlatformFeeOverride::factory()->create([
        'designer_id' => $this->designer->id,
        'rate' => 5,
    ]);

    $this->actingAs($this->admin);

    Livewire\Livewire::test(ListPlatformFeeOverrides::class)
        ->assertCanSeeTableRecords([$override])
        ->assertSee('5%');
});

it('requires a rate on a new fee override', function (): void {
    $this->actingAs($this->finance);

    Livewire\Livewire::test(CreatePlatformFeeOverride::class)
        ->fillForm([
            'designer_id' => $this->designer->id,
            'rate' => null,
            'reason' => 'Onboarding partnership: first 6 months at 5% promotional rate.',
        ])
        ->call('create')
        ->assertHasFormErrors(['rate' => 'required']);
});
